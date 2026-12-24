<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_cannot_access_admin_endpoints(): void
    {
        $freeUser = User::factory()->create(['role' => 'free']);
        $proUser = User::factory()->create(['role' => 'pro']);

        $res1 = $this->actingAs($freeUser)->getJson('/api/admin/users');
        $res1->assertStatus(403)
            ->assertJson([
                'success' => false,
                'message' => 'Akses ditolak. Fitur ini hanya untuk Administrator.',
            ]);

        $res2 = $this->actingAs($proUser)->getJson('/api/admin/projects');
        $res2->assertStatus(403)
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_admin_can_list_all_users(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user1 = User::factory()->create(['name' => 'User One', 'role' => 'free']);
        $user2 = User::factory()->create(['name' => 'User Two', 'role' => 'pro']);

        Project::create([
            'user_id' => $user1->id,
            'project_name' => 'P1',
            'subdomain' => 'p1',
        ]);

        $response = $this->actingAs($admin)->getJson('/api/admin/users');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ])
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'name', 'email', 'role', 'projects_count', 'created_at'],
                ],
            ]);
    }

    public function test_admin_can_update_user_role(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create(['role' => 'free']);

        $response = $this->actingAs($admin)->putJson("/api/admin/users/{$user->id}/role", [
            'role' => 'pro',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Role pengguna berhasil diubah menjadi pro.',
                'data' => [
                    'id' => $user->id,
                    'role' => 'pro',
                ],
            ]);

        $this->assertEquals('pro', $user->fresh()->role);
    }

    public function test_admin_can_list_all_projects(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $owner = User::factory()->create(['name' => 'Project Owner']);

        $project = Project::create([
            'user_id' => $owner->id,
            'project_name' => 'Web Global',
            'subdomain' => 'global-site',
            'status' => 'active',
        ]);

        $project->deployments()->create([
            'version' => 'v1',
            'file_path' => 'sites/global-site/v1',
            'file_size' => '2.0 MB',
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->getJson('/api/admin/projects');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    [
                        'id' => $project->id,
                        'project_name' => 'Web Global',
                        'subdomain' => 'global-site',
                        'status' => 'active',
                        'owner' => [
                            'id' => $owner->id,
                            'name' => 'Project Owner',
                        ],
                        'active_version' => 'v1',
                    ],
                ],
            ]);
    }

    public function test_admin_can_update_project_status(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $project = Project::create([
            'user_id' => $admin->id,
            'project_name' => 'Suspended Test',
            'subdomain' => 'suspend-me',
            'status' => 'active',
        ]);

        $response = $this->actingAs($admin)->putJson("/api/admin/projects/{$project->id}/status", [
            'status' => 'suspended',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Status project berhasil diubah menjadi suspended.',
                'data' => [
                    'id' => $project->id,
                    'status' => 'suspended',
                ],
            ]);

        $this->assertEquals('suspended', $project->fresh()->status);
    }
}
