<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminController extends Controller
{
    /**
     * List all users with projects count.
     */
    public function users(): JsonResponse
    {
        $users = User::withCount('projects')->latest()->get();

        $data = $users->map(function (User $user) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'projects_count' => $user->projects_count,
                'created_at' => $user->created_at?->toISOString() ?? now()->toISOString(),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
        ], 200);
    }

    /**
     * Update user role.
     */
    public function updateUserRole(Request $request, int $id): JsonResponse
    {
        $user = User::find($id);

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Pengguna tidak ditemukan.',
            ], 404);
        }

        $validated = $request->validate([
            'role' => ['required', 'string', 'in:free,pro,admin'],
        ]);

        $user->update([
            'role' => $validated['role'],
        ]);

        return response()->json([
            'success' => true,
            'message' => "Role pengguna berhasil diubah menjadi {$user->role}.",
            'data' => [
                'id' => $user->id,
                'role' => $user->role,
            ],
        ], 200);
    }

    /**
     * List all projects across the platform.
     */
    public function projects(): JsonResponse
    {
        $projects = Project::with(['user', 'activeDeployment'])
            ->latest()
            ->get();

        $data = $projects->map(function (Project $project) {
            return [
                'id' => $project->id,
                'project_name' => $project->project_name,
                'subdomain' => $project->subdomain,
                'custom_domain' => $project->custom_domain,
                'status' => $project->status,
                'live_url' => $project->live_url,
                'subdomain_url' => $project->subdomain_url,
                'custom_domain_url' => $project->custom_domain_url,
                'owner' => $project->user ? [
                    'id' => $project->user->id,
                    'name' => $project->user->name,
                    'email' => $project->user->email,
                ] : null,
                'active_version' => $project->activeDeployment?->version ?? 'v1',
                'created_at' => $project->created_at?->toISOString() ?? now()->toISOString(),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
        ], 200);
    }

    /**
     * Toggle or set project status (active/suspended).
     */
    public function updateProjectStatus(Request $request, int $id): JsonResponse
    {
        $project = Project::find($id);

        if (!$project) {
            return response()->json([
                'success' => false,
                'message' => 'Project tidak ditemukan.',
            ], 404);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:active,suspended'],
        ]);

        $project->update([
            'status' => $validated['status'],
        ]);

        return response()->json([
            'success' => true,
            'message' => "Status project berhasil diubah menjadi {$project->status}.",
            'data' => [
                'id' => $project->id,
                'status' => $project->status,
            ],
        ], 200);
    }
}
