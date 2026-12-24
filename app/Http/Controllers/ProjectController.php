<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\GitHubService;
use App\Services\HostSyncService;
use App\Services\SiteDeploymentService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProjectController extends Controller
{
    public function __construct(
        protected SiteDeploymentService $deploymentService,
        protected HostSyncService $hostSyncService,
        protected GitHubService $githubService
    ) {}

    /**
     * List user projects.
     */
    public function index(Request $request): JsonResponse
    {
        $projects = $request->user()->projects()
            ->with(['activeDeployment'])
            ->latest()
            ->get();

        $data = $projects->map(function (Project $project) {
            $active = $project->activeDeployment;
            return [
                'id' => $project->id,
                'project_name' => $project->project_name,
                'subdomain' => $project->subdomain,
                'custom_domain' => $project->custom_domain,
                'github_repo' => $project->github_repo,
                'github_branch' => $project->github_branch,
                'github_root_dir' => $project->github_root_dir,
                'status' => $project->status,
                'live_url' => $project->live_url,
                'subdomain_url' => $project->subdomain_url,
                'custom_domain_url' => $project->custom_domain_url,
                'subdomain_in_hosts' => $project->subdomain_in_hosts,
                'custom_domain_in_hosts' => $project->custom_domain_in_hosts,
                'created_at' => $project->created_at?->toISOString() ?? now()->toISOString(),
                'active_deployment' => $active ? [
                    'id' => $active->id,
                    'version' => $active->version,
                    'file_size' => $active->file_size,
                    'created_at' => $active->created_at?->toISOString() ?? now()->toISOString(),
                ] : null,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
        ], 200);
    }

    /**
     * Create project and upload initial deployment (v1).
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $quota = $user->getQuota();

        // 1. Quota Project Limit Check
        if ($quota['used_projects'] >= $quota['max_projects']) {
            return response()->json([
                'success' => false,
                'message' => "Batas kuota project telah tercapai ({$quota['max_projects']} project). Upgrade ke Pro untuk membuat lebih banyak project.",
                'errors' => [
                    'quota' => ["Batas kuota project telah tercapai ({$quota['max_projects']} project)."],
                ],
            ], 422);
        }

        // 2. Validate input fields
        $request->validate([
            'project_name' => ['required', 'string', 'max:100'],
            'subdomain' => [
                'required',
                'string',
                'min:3',
                'max:50',
                'regex:/^[a-z0-9-]+$/',
                'unique:projects,subdomain',
                'not_in:api,admin,auth,sites,dashboard,storage,system,root,deployin',
            ],
            'file' => ['required_without_all:files,github_repo', 'file'],
            'files' => ['required_without_all:file,github_repo', 'array', 'min:1'],
            'files.*' => ['file'],
            'github_repo' => ['required_without_all:file,files', 'string', 'max:255'],
            'github_branch' => ['nullable', 'string', 'max:100'],
            'github_root_dir' => ['nullable', 'string', 'max:100'],
        ], [
            'subdomain.regex' => 'Subdomain hanya boleh mengandung huruf kecil, angka, dan tanda hubung (-).',
            'subdomain.unique' => 'Subdomain ini sudah digunakan oleh pengguna lain.',
            'subdomain.not_in' => 'Subdomain ini dicadangkan oleh sistem dan tidak dapat digunakan.',
            'file.required_without_all' => 'Harap unggah file .zip/.html atau pilih repository GitHub.',
        ]);

        $subdomain = strtolower($request->input('subdomain'));
        $version = 'v1';
        $githubRepo = null;
        $githubBranch = null;
        $githubRootDir = null;

        if ($request->filled('github_repo')) {
            $maxSizeBytes = $quota['max_file_size_mb'] * 1024 * 1024;
            try {
                $ghResult = $this->githubService->cloneAndDeploy(
                    (string) $request->input('github_repo'),
                    $request->input('github_branch'),
                    $subdomain,
                    $version,
                    $maxSizeBytes,
                    $user->github_token,
                    $request->input('github_root_dir')
                );
                $filePath = $ghResult['file_path'];
                $totalSize = $ghResult['bytes'];
                $githubRepo = $ghResult['repo'];
                $githubBranch = $ghResult['branch'];
                $githubRootDir = $request->input('github_root_dir') ?: null;
            } catch (Exception $e) {
                $this->deploymentService->deleteSite($subdomain);
                return response()->json([
                    'success' => false,
                    'message' => 'Gagal deploy dari repository GitHub',
                    'errors' => [
                        'github_repo' => [$e->getMessage()],
                    ],
                ], 422);
            }
        } else {
            [$uploadKind, $totalSize, $singleFile, $multiFiles] = $this->resolveUploadedPayload($request, $quota['max_file_size_mb']);

            // 4. Validate & Extract/Deploy Upload
            try {
                $filePath = $this->deployByKind($uploadKind, $singleFile, $multiFiles, $subdomain, $version);
            } catch (Exception $e) {
                $this->deploymentService->deleteSite($subdomain);
                return response()->json([
                    'success' => false,
                    'message' => 'Validasi file gagal',
                    'errors' => [
                        'file' => [$e->getMessage()],
                    ],
                ], 422);
            }
        }

        // 5. Save Project & Deployment in DB
        DB::beginTransaction();
        try {
            $project = $user->projects()->create([
                'project_name' => $request->input('project_name'),
                'subdomain' => $subdomain,
                'github_repo' => $githubRepo,
                'github_branch' => $githubBranch,
                'github_root_dir' => $githubRootDir,
                'status' => 'active',
            ]);

            $deployment = $project->deployments()->create([
                'version' => $version,
                'file_path' => $filePath,
                'is_active' => true,
                'file_size' => $this->deploymentService->formatFileSize($totalSize),
            ]);

            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            $this->deploymentService->deleteSite($subdomain);
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan project: ' . $e->getMessage(),
            ], 500);
        }

        $syncResult = config('app.deployin_site_path_mode')
            ? ['synced' => false]
            : $this->hostSyncService->trySync();

        return response()->json([
            'success' => true,
            'message' => 'Project berhasil dibuat dan dideploy.',
            'data' => [
                'id' => $project->id,
                'project_name' => $project->project_name,
                'subdomain' => $project->subdomain,
                'github_repo' => $project->github_repo,
                'github_branch' => $project->github_branch,
                'github_root_dir' => $project->github_root_dir,
                'status' => $project->status,
                'live_url' => $project->live_url,
                'subdomain_url' => $project->subdomain_url,
                'subdomain_in_hosts' => $project->subdomain_in_hosts,
                'hosts_synced' => $syncResult['synced'],
                'active_deployment' => [
                    'id' => $deployment->id,
                    'version' => $deployment->version,
                    'is_active' => true,
                ],
            ],
        ], 201);
    }

    /**
     * Get project details and deployment history.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $project = $request->user()->projects()
            ->with(['deployments'])
            ->find($id);

        if (!$project) {
            return response()->json([
                'success' => false,
                'message' => 'Project tidak ditemukan.',
            ], 404);
        }

        $deployments = $project->deployments->map(function ($dep) {
            return [
                'id' => $dep->id,
                'version' => $dep->version,
                'is_active' => (bool) $dep->is_active,
                'file_size' => $dep->file_size,
                'created_at' => $dep->created_at?->toISOString() ?? now()->toISOString(),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $project->id,
                'project_name' => $project->project_name,
                'subdomain' => $project->subdomain,
                'custom_domain' => $project->custom_domain,
                'github_repo' => $project->github_repo,
                'github_branch' => $project->github_branch,
                'github_root_dir' => $project->github_root_dir,
                'status' => $project->status,
                'live_url' => $project->live_url,
                'subdomain_url' => $project->subdomain_url,
                'custom_domain_url' => $project->custom_domain_url,
                'subdomain_in_hosts' => $project->subdomain_in_hosts,
                'custom_domain_in_hosts' => $project->custom_domain_in_hosts,
                'deployments' => $deployments,
            ],
        ], 200);
    }

    /**
     * Upload and deploy a new version (v2, v3, ...).
     */
    public function deploy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $project = $user->projects()->find($id);

        if (!$project) {
            return response()->json([
                'success' => false,
                'message' => 'Project tidak ditemukan.',
            ], 404);
        }

        $quota = $user->getQuota();

        $request->validate([
            'file' => ['required_without:files', 'file'],
            'files' => ['required_without:file', 'array', 'min:1'],
            'files.*' => ['file'],
        ], [
            'file.required_without' => 'Harap unggah file .zip atau .html.',
        ]);

        [$uploadKind, $totalSize, $singleFile, $multiFiles] = $this->resolveUploadedPayload($request, $quota['max_file_size_mb']);

        $newVersion = $this->nextVersionLabel($project);

        // Validate & Extract/Deploy Upload
        try {
            $filePath = $this->deployByKind($uploadKind, $singleFile, $multiFiles, $project->subdomain, $newVersion);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi file gagal',
                'errors' => [
                    'file' => [$e->getMessage()],
                ],
            ], 422);
        }

        DB::beginTransaction();
        try {
            // Deactivate previous active deployments
            $project->deployments()->where('is_active', true)->update(['is_active' => false]);

            $deployment = $project->deployments()->create([
                'version' => $newVersion,
                'file_path' => $filePath,
                'is_active' => true,
                'file_size' => $this->deploymentService->formatFileSize($totalSize),
            ]);

            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan deployment: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Versi baru berhasil di-deploy.',
            'data' => [
                'id' => $deployment->id,
                'version' => $deployment->version,
                'is_active' => true,
                'created_at' => $deployment->created_at?->toISOString() ?? now()->toISOString(),
            ],
        ], 201);
    }

    /**
     * Pull latest commit from linked GitHub repository and deploy as a new version.
     */
    public function syncGithub(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $project = $user->projects()->find($id);

        if (!$project) {
            return response()->json([
                'success' => false,
                'message' => 'Project tidak ditemukan.',
            ], 404);
        }

        if (empty($project->github_repo)) {
            return response()->json([
                'success' => false,
                'message' => 'Project ini belum terhubung ke repository GitHub.',
            ], 422);
        }

        $quota = $user->getQuota();
        $maxSizeBytes = $quota['max_file_size_mb'] * 1024 * 1024;
        $newVersion = $this->nextVersionLabel($project);

        try {
            $ghResult = $this->githubService->cloneAndDeploy(
                $project->github_repo,
                $project->github_branch,
                $project->subdomain,
                $newVersion,
                $maxSizeBytes,
                $user->github_token,
                $project->github_root_dir
            );
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal sinkronisasi dari GitHub: ' . $e->getMessage(),
            ], 422);
        }

        DB::beginTransaction();
        try {
            $project->deployments()->where('is_active', true)->update(['is_active' => false]);

            $deployment = $project->deployments()->create([
                'version' => $newVersion,
                'file_path' => $ghResult['file_path'],
                'is_active' => true,
                'file_size' => $this->deploymentService->formatFileSize($ghResult['bytes']),
            ]);

            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan deployment: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => "Sinkronisasi dari GitHub ({$project->github_repo}) berhasil sebagai {$newVersion}.",
            'data' => [
                'id' => $deployment->id,
                'version' => $deployment->version,
                'is_active' => true,
                'created_at' => $deployment->created_at?->toISOString() ?? now()->toISOString(),
            ],
        ], 201);
    }

    /**
     * Compute next sequential deployment version string (v1, v2, ...).
     */
    protected function nextVersionLabel(Project $project): string
    {
        $latestDep = $project->deployments()->orderBy('id', 'desc')->first();
        if ($latestDep && preg_match('/v(\d+)/', $latestDep->version, $matches)) {
            return 'v' . (intval($matches[1]) + 1);
        }

        return 'v' . ($project->deployments()->count() + 1);
    }

    /**
     * Rollback to an older deployment.
     */
    public function rollback(Request $request, int $id, int $deploymentId): JsonResponse
    {
        $project = $request->user()->projects()->find($id);

        if (!$project) {
            return response()->json([
                'success' => false,
                'message' => 'Project tidak ditemukan.',
            ], 404);
        }

        $targetDeployment = $project->deployments()->find($deploymentId);

        if (!$targetDeployment) {
            return response()->json([
                'success' => false,
                'message' => 'Deployment tidak ditemukan.',
            ], 404);
        }

        try {
            $this->deploymentService->syncCurrent($project->subdomain, $targetDeployment->version);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengubah versi aktif di storage: ' . $e->getMessage(),
            ], 500);
        }

        DB::transaction(function () use ($project, $targetDeployment) {
            $project->deployments()->update(['is_active' => false]);
            $targetDeployment->update(['is_active' => true]);
        });

        return response()->json([
            'success' => true,
            'message' => "Berhasil rollback ke versi {$targetDeployment->version}.",
            'data' => [
                'active_version' => $targetDeployment->version,
                'deployment_id' => $targetDeployment->id,
            ],
        ], 200);
    }

    /**
     * Set custom domain (Pro or Admin user only).
     */
    public function customDomain(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        if ($user->role === 'free') {
            return response()->json([
                'success' => false,
                'message' => 'Upgrade ke Pro untuk menggunakan Custom Domain.',
            ], 403);
        }

        $project = $user->projects()->find($id);

        if (!$project) {
            return response()->json([
                'success' => false,
                'message' => 'Project tidak ditemukan.',
            ], 404);
        }

        $rawDomain = (string) $request->input('custom_domain', '');
        $normalized = strtolower(trim($rawDomain));
        $normalized = preg_replace('#^https?://#i', '', $normalized) ?? $normalized;
        $normalized = explode('/', $normalized)[0];
        $normalized = explode(':', $normalized)[0];
        $normalized = trim($normalized, '. ');

        $request->merge(['custom_domain' => $normalized]);

        $request->validate([
            'custom_domain' => [
                'required',
                'string',
                'max:255',
                'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/',
                Rule::unique('projects', 'custom_domain')->ignore($project->id),
            ],
        ], [
            'custom_domain.regex' => 'Format domain tidak valid. Contoh: portofoliosaya.com atau webku.test',
            'custom_domain.unique' => 'Domain ini sudah digunakan oleh project lain.',
        ]);

        $project->update([
            'custom_domain' => $normalized,
        ]);

        $productionPathMode = (bool) config('app.deployin_site_path_mode');
        $syncResult = $productionPathMode
            ? ['synced' => false]
            : $this->hostSyncService->trySync();

        return response()->json([
            'success' => true,
            'message' => $productionPathMode
                ? 'Alias domain demo tersimpan. Situs dapat dibuka melalui path project tanpa konfigurasi DNS.'
                : 'Custom domain berhasil disimpan.',
            'data' => [
                'custom_domain' => $project->custom_domain,
                'custom_domain_url' => $project->custom_domain_url,
                'custom_domain_in_hosts' => $project->custom_domain_in_hosts,
                'live_url' => $project->live_url,
                'hosts_synced' => $syncResult['synced'],
                'hosts_entry' => $productionPathMode ? null : "127.0.0.1 {$project->custom_domain}",
            ],
        ], 200);
    }

    /**
     * Delete project and all associated files.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $project = $request->user()->projects()->find($id);

        if (!$project) {
            return response()->json([
                'success' => false,
                'message' => 'Project tidak ditemukan.',
            ], 404);
        }

        $subdomain = $project->subdomain;

        // Delete files from storage
        $this->deploymentService->deleteSite($subdomain);

        // Delete from database
        $project->delete();

        $this->hostSyncService->trySync();

        return response()->json([
            'success' => true,
            'message' => 'Project dan seluruh file statis berhasil dihapus.',
        ], 200);
    }

    /**
     * Validate upload type (ZIP, standalone HTML, or multiple static files) and quota size.
     *
     * @return array{0: string, 1: int, 2: ?\Illuminate\Http\UploadedFile, 3: array<int, \Illuminate\Http\UploadedFile>}
     *
     * @throws ValidationException
     */
    protected function resolveUploadedPayload(Request $request, int $maxFileSizeMb): array
    {
        $maxSizeBytes = $maxFileSizeMb * 1024 * 1024;

        if ($request->hasFile('files')) {
            $files = $request->file('files');
            $totalSize = array_reduce($files, fn (int $sum, $f) => $sum + (int) $f->getSize(), 0);

            if ($totalSize > $maxSizeBytes) {
                throw ValidationException::withMessages([
                    'file' => ["Total ukuran file melebihi batas kuota {$maxFileSizeMb} MB."],
                ]);
            }

            return ['multi', $totalSize, null, $files];
        }

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());

        if (!in_array($ext, ['zip', 'html', 'htm'], true)) {
            throw ValidationException::withMessages([
                'file' => ['File harus berekstensi .zip atau .html.'],
            ]);
        }

        $size = (int) $file->getSize();
        if ($size > $maxSizeBytes) {
            throw ValidationException::withMessages([
                'file' => ["Ukuran file melebihi batas kuota {$maxFileSizeMb} MB."],
            ]);
        }

        return [$ext === 'zip' ? 'zip' : 'html', $size, $file, []];
    }

    /**
     * Dispatch deployment according to resolved upload kind.
     *
     * @param  array<int, \Illuminate\Http\UploadedFile>  $multiFiles
     */
    protected function deployByKind(
        string $kind,
        ?\Illuminate\Http\UploadedFile $singleFile,
        array $multiFiles,
        string $subdomain,
        string $version
    ): string {
        if ($kind === 'zip' && $singleFile) {
            return $this->deploymentService->extractZip($singleFile, $subdomain, $version);
        }

        if ($kind === 'html' && $singleFile) {
            return $this->deploymentService->deployHtmlFile($singleFile, $subdomain, $version);
        }

        return $this->deploymentService->deployMultipleFiles($multiFiles, $subdomain, $version);
    }
}
