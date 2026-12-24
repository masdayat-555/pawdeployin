<?php

namespace App\Services;

use Exception;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use ZipArchive;

class GitHubService
{
    public function __construct(
        protected SiteDeploymentService $deploymentService
    ) {}

    /**
     * Build a pre-configured GitHub API HTTP client.
     */
    protected function client(?string $token = null): PendingRequest
    {
        $req = Http::withHeaders([
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'DeployIn-PaaS',
            'X-GitHub-Api-Version' => '2022-11-28',
        ])->timeout(25);

        if (!empty($token)) {
            $req = $req->withToken($token);
        }

        return $req;
    }

    /**
     * Normalize owner/repo or GitHub URL into canonical "owner/repo".
     *
     * @throws Exception
     */
    public function parseRepoInput(string $input): string
    {
        $trimmed = trim($input);
        $trimmed = preg_replace('#^https?://(www\.)?github\.com/#i', '', $trimmed) ?? $trimmed;
        $trimmed = preg_replace('#\.git$#i', '', $trimmed) ?? $trimmed;
        $trimmed = trim($trimmed, '/');

        // Handle pasted URLs like owner/repo/tree/main
        $parts = explode('/', $trimmed);
        if (count($parts) >= 2) {
            $trimmed = $parts[0] . '/' . $parts[1];
        }

        if (!preg_match('/^[a-zA-Z0-9_.-]+\/[a-zA-Z0-9_.-]+$/', $trimmed)) {
            throw new Exception('Format repository GitHub tidak valid. Gunakan format owner/nama-repo atau URL GitHub.');
        }

        return $trimmed;
    }

    /**
     * Verify a Personal Access Token / OAuth token and return GitHub user info.
     *
     * @return array{username: string, avatar: ?string, name: string}
     *
     * @throws Exception
     */
    public function verifyToken(string $token): array
    {
        $response = $this->client($token)->get('https://api.github.com/user');

        if ($response->failed()) {
            throw new Exception('Token GitHub tidak valid atau telah kedaluwarsa.');
        }

        $data = $response->json();

        if (empty($data['login'])) {
            throw new Exception('Gagal membaca profil akun GitHub.');
        }

        return [
            'username' => $data['login'],
            'avatar' => $data['avatar_url'] ?? null,
            'name' => $data['name'] ?? $data['login'],
        ];
    }

    /**
     * Fetch repositories either for the connected GitHub token or a public GitHub username.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws Exception
     */
    public function listRepositories(?string $token = null, ?string $publicUsername = null): array
    {
        $cleanUsername = trim((string) $publicUsername);

        if ($cleanUsername !== '') {
            if (!preg_match('/^[a-zA-Z0-9-]+$/', $cleanUsername)) {
                throw new Exception('Username GitHub tidak valid.');
            }
            $response = $this->client($token)->get("https://api.github.com/users/{$cleanUsername}/repos", [
                'sort' => 'updated',
                'per_page' => 50,
            ]);
        } elseif (!empty($token)) {
            $response = $this->client($token)->get('https://api.github.com/user/repos', [
                'sort' => 'updated',
                'per_page' => 50,
                'affiliation' => 'owner,collaborator',
            ]);
        } else {
            throw new Exception('Hubungkan akun GitHub atau masukkan username GitHub terlebih dahulu.');
        }

        if ($response->status() === 404) {
            throw new Exception("Akun GitHub '{$cleanUsername}' tidak ditemukan.");
        }

        if ($response->failed()) {
            $msg = $response->json('message') ?: 'Gagal mengambil daftar repository dari GitHub.';
            throw new Exception($msg);
        }

        $items = $response->json();
        if (!is_array($items)) {
            return [];
        }

        return array_values(array_map(function (array $repo) {
            return [
                'id' => $repo['id'] ?? null,
                'name' => $repo['name'] ?? '',
                'full_name' => $repo['full_name'] ?? '',
                'private' => (bool) ($repo['private'] ?? false),
                'description' => $repo['description'] ?? null,
                'default_branch' => $repo['default_branch'] ?? 'main',
                'language' => $repo['language'] ?? null,
                'html_url' => $repo['html_url'] ?? null,
                'updated_at' => $repo['updated_at'] ?? null,
            ];
        }, $items));
    }

    /**
     * List branches for a repository.
     *
     * @return array<int, string>
     *
     * @throws Exception
     */
    public function listBranches(string $repoInput, ?string $token = null): array
    {
        $repo = $this->parseRepoInput($repoInput);
        $response = $this->client($token)->get("https://api.github.com/repos/{$repo}/branches", [
            'per_page' => 50,
        ]);

        if ($response->failed()) {
            throw new Exception("Gagal mengambil daftar branch untuk {$repo}.");
        }

        $items = $response->json();
        if (!is_array($items)) {
            return [];
        }

        return array_values(array_filter(array_map(fn ($b) => $b['name'] ?? null, $items)));
    }

    /**
     * Clone/download repository archive from GitHub and deploy static site files.
     *
     * @return array{file_path: string, bytes: int, repo: string, branch: string}
     *
     * @throws Exception
     */
    public function cloneAndDeploy(
        string $repoInput,
        ?string $branch,
        string $subdomain,
        string $version,
        int $maxSizeBytes,
        ?string $token = null,
        ?string $rootDir = null
    ): array {
        $repo = $this->parseRepoInput($repoInput);
        $targetBranch = trim((string) $branch);

        if ($targetBranch === '') {
            $repoRes = $this->client($token)->get("https://api.github.com/repos/{$repo}");
            if ($repoRes->successful() && !empty($repoRes->json('default_branch'))) {
                $targetBranch = $repoRes->json('default_branch');
            } else {
                $targetBranch = 'main';
            }
        }

        if (!preg_match('/^[a-zA-Z0-9._\/-]+$/', $targetBranch) || str_contains($targetBranch, '..')) {
            throw new Exception('Nama branch GitHub tidak valid.');
        }

        $tempBase = storage_path('app/temp/github_' . uniqid('', true));
        $zipPath = $tempBase . '.zip';
        File::ensureDirectoryExists(dirname($tempBase));

        try {
            $archiveRes = $this->client($token)->get(
                "https://api.github.com/repos/{$repo}/zipball/" . rawurlencode($targetBranch)
            );

            if ($archiveRes->successful() && strlen($archiveRes->body()) > 0) {
                if (strlen($archiveRes->body()) > $maxSizeBytes) {
                    $maxMb = round($maxSizeBytes / (1024 * 1024), 1);
                    throw new Exception("Ukuran repository melebihi batas kuota {$maxMb} MB.");
                }

                file_put_contents($zipPath, $archiveRes->body());

                $zip = new ZipArchive();
                if ($zip->open($zipPath) !== true) {
                    throw new Exception('Gagal membuka arsip repository dari GitHub.');
                }

                File::makeDirectory($tempBase, 0755, true);
                $zip->extractTo($tempBase);
                $zip->close();

                // GitHub zipball wraps contents inside a single owner-repo-sha directory
                $sourceRoot = $tempBase;
                $topDirs = File::directories($tempBase);
                $topFiles = File::files($tempBase);
                if (count($topDirs) === 1 && count($topFiles) === 0) {
                    $sourceRoot = $topDirs[0];
                }
            } else {
                // Fallback to git CLI shallow clone when zipball API is unavailable (e.g. rate limit)
                if (!app()->environment('testing')) {
                    $sourceRoot = $this->cloneWithGitCli($repo, $targetBranch, $tempBase, $token);
                } else {
                    $msg = $archiveRes->json('message') ?: "Repository '{$repo}' (branch '{$targetBranch}') tidak ditemukan atau bersifat private.";
                    throw new Exception($msg);
                }
            }

            $deployed = $this->deploymentService->deployFromDirectory(
                $sourceRoot,
                $subdomain,
                $version,
                $rootDir,
                $maxSizeBytes
            );

            return [
                'file_path' => $deployed['file_path'],
                'bytes' => $deployed['bytes'],
                'repo' => $repo,
                'branch' => $targetBranch,
            ];
        } finally {
            if (File::exists($zipPath)) {
                @unlink($zipPath);
            }
            if (File::isDirectory($tempBase)) {
                File::deleteDirectory($tempBase);
            }
        }
    }

    /**
     * Fallback shallow git clone using system git CLI.
     *
     * @throws Exception
     */
    protected function cloneWithGitCli(string $repo, string $branch, string $destDir, ?string $token = null): string
    {
        $url = "https://github.com/{$repo}.git";
        $cmdParts = ['git', 'clone', '--depth', '1', '--branch', escapeshellarg($branch)];

        if (!empty($token)) {
            $basicAuth = base64_encode("x-access-token:{$token}");
            $cmdParts[] = '-c';
            $cmdParts[] = escapeshellarg("http.extraheader=Authorization: Basic {$basicAuth}");
        }

        $cmdParts[] = escapeshellarg($url);
        $cmdParts[] = escapeshellarg($destDir);

        $cmd = implode(' ', $cmdParts) . ' 2>&1';
        $output = [];
        $exitCode = 0;
        exec($cmd, $output, $exitCode);

        if ($exitCode !== 0 || !File::isDirectory($destDir)) {
            throw new Exception("Gagal meng-clone repository GitHub '{$repo}' (branch '{$branch}'). Pastikan repo bersifat publik atau akun GitHub sudah terhubung.");
        }

        return $destDir;
    }
}
