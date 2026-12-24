<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\GitHubService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GitHubController extends Controller
{
    public function __construct(
        protected GitHubService $githubService
    ) {}

    /**
     * Get current user's GitHub connection status.
     */
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'data' => [
                'connected' => !empty($user->github_token),
                'github_username' => $user->github_username,
                'github_avatar' => $user->github_avatar,
                'oauth_enabled' => !empty(config('services.github.client_id')) && !empty(config('services.github.client_secret')),
            ],
        ], 200);
    }

    /**
     * Connect user's GitHub account using a Personal Access Token (PAT).
     */
    public function connectToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'min:10', 'max:255'],
        ], [
            'token.required' => 'Personal Access Token GitHub wajib diisi.',
        ]);

        try {
            $profile = $this->githubService->verifyToken(trim($validated['token']));
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => [
                    'token' => [$e->getMessage()],
                ],
            ], 422);
        }

        $user = $request->user();
        $user->update([
            'github_username' => $profile['username'],
            'github_avatar' => $profile['avatar'],
            'github_token' => trim($validated['token']),
        ]);

        return response()->json([
            'success' => true,
            'message' => "Akun GitHub @{$profile['username']} berhasil dihubungkan.",
            'data' => [
                'connected' => true,
                'github_username' => $user->github_username,
                'github_avatar' => $user->github_avatar,
            ],
        ], 200);
    }

    /**
     * Disconnect GitHub account from user profile.
     */
    public function disconnect(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->update([
            'github_username' => null,
            'github_avatar' => null,
            'github_token' => null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Koneksi akun GitHub berhasil diputus.',
        ], 200);
    }

    /**
     * List repositories from connected GitHub account or a public GitHub username.
     */
    public function repos(Request $request): JsonResponse
    {
        $user = $request->user();
        $publicUsername = $request->query('username');

        try {
            $repos = $this->githubService->listRepositories(
                $user->github_token,
                is_string($publicUsername) ? $publicUsername : null
            );
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $repos,
        ], 200);
    }

    /**
     * List branches for a given repository.
     */
    public function branches(Request $request): JsonResponse
    {
        $repo = (string) $request->query('repo', '');
        if ($repo === '') {
            return response()->json([
                'success' => false,
                'message' => 'Parameter repo wajib diisi.',
            ], 422);
        }

        try {
            $branches = $this->githubService->listBranches($repo, $request->user()->github_token);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $branches,
        ], 200);
    }

    /**
     * Generate GitHub OAuth authorization URL (when GITHUB_CLIENT_ID is configured).
     */
    public function oauthRedirect(Request $request): JsonResponse
    {
        $clientId = config('services.github.client_id');
        $clientSecret = config('services.github.client_secret');

        if (empty($clientId) || empty($clientSecret)) {
            return response()->json([
                'success' => false,
                'message' => 'GitHub OAuth belum dikonfigurasi di .env. Gunakan Personal Access Token atau Username GitHub.',
            ], 422);
        }

        $state = Str::random(40);
        Cache::put("github_oauth_state:{$state}", $request->user()->id, now()->addMinutes(10));

        $query = http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => config('services.github.redirect'),
            'scope' => 'read:user repo',
            'state' => $state,
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'url' => 'https://github.com/login/oauth/authorize?' . $query,
            ],
        ], 200);
    }

    /**
     * Handle GitHub OAuth callback and redirect back to frontend.
     */
    public function oauthCallback(Request $request): RedirectResponse
    {
        $frontendUrl = env('FRONTEND_URL', 'http://localhost:5173');
        $code = (string) $request->query('code', '');
        $state = (string) $request->query('state', '');

        $userId = Cache::pull("github_oauth_state:{$state}");
        if (!$userId || $code === '') {
            return redirect()->away("{$frontendUrl}/projects/new?github_error=invalid_state");
        }

        $user = User::find($userId);
        if (!$user) {
            return redirect()->away("{$frontendUrl}/projects/new?github_error=user_not_found");
        }

        try {
            $tokenRes = Http::asForm()
                ->withHeaders(['Accept' => 'application/json'])
                ->post('https://github.com/login/oauth/access_token', [
                    'client_id' => config('services.github.client_id'),
                    'client_secret' => config('services.github.client_secret'),
                    'code' => $code,
                    'redirect_uri' => config('services.github.redirect'),
                ]);

            $accessToken = $tokenRes->json('access_token');
            if (empty($accessToken)) {
                return redirect()->away("{$frontendUrl}/projects/new?github_error=token_failed");
            }

            $profile = $this->githubService->verifyToken($accessToken);
            $user->update([
                'github_username' => $profile['username'],
                'github_avatar' => $profile['avatar'],
                'github_token' => $accessToken,
            ]);

            return redirect()->away("{$frontendUrl}/projects/new?github=connected");
        } catch (Exception) {
            return redirect()->away("{$frontendUrl}/projects/new?github_error=oauth_failed");
        }
    }
}
