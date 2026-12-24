<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use ZipArchive;

class GitHubIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function buildRepoZipBytes(array $files): string
    {
        $temp = tempnam(sys_get_temp_dir(), 'gh_repo_') . '.zip';
        $zip = new ZipArchive();
        $zip->open($temp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString('owner-repo-abcdef/' . $name, $content);
        }
        $zip->close();

        $bytes = file_get_contents($temp);
        @unlink($temp);
        return $bytes;
    }

    public function test_user_can_connect_and_disconnect_github_with_token(): void
    {
        $user = User::factory()->create(['role' => 'free']);

        Http::fake([
            'https://api.github.com/user' => Http::response([
                'login' => 'masdayat-555',
                'avatar_url' => 'https://avatars.githubusercontent.com/u/1',
                'name' => 'Salim Hidayat',
            ], 200),
        ]);

        $res = $this->actingAs($user)->postJson('/api/github/connect-token', [
            'token' => 'ghp_valid_sample_token_123456',
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'connected' => true,
                    'github_username' => 'masdayat-555',
                ],
            ]);

        $this->assertEquals('masdayat-555', $user->fresh()->github_username);
        $this->assertNotEmpty($user->fresh()->github_token);

        $statusRes = $this->actingAs($user)->getJson('/api/github/status');
        $statusRes->assertStatus(200)
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.github_username', 'masdayat-555');

        $this->actingAs($user)->deleteJson('/api/github/disconnect')
            ->assertStatus(200);

        $this->assertNull($user->fresh()->github_username);
        $this->assertNull($user->fresh()->github_token);
    }

    public function test_user_can_list_public_and_connected_github_repositories(): void
    {
        $user = User::factory()->create([
            'role' => 'free',
            'github_username' => 'masdayat-555',
            'github_token' => 'ghp_secret_token',
        ]);

        Http::fake([
            'https://api.github.com/user/repos*' => Http::response([
                [
                    'id' => 101,
                    'name' => 'portofolio-web',
                    'full_name' => 'masdayat-555/portofolio-web',
                    'private' => true,
                    'description' => 'Static portfolio site',
                    'default_branch' => 'main',
                    'language' => 'HTML',
                    'html_url' => 'https://github.com/masdayat-555/portofolio-web',
                    'updated_at' => '2026-12-01T00:00:00Z',
                ],
            ], 200),
            'https://api.github.com/users/octocat/repos*' => Http::response([
                [
                    'id' => 202,
                    'name' => 'hello-world',
                    'full_name' => 'octocat/hello-world',
                    'private' => false,
                    'description' => 'Sample repo',
                    'default_branch' => 'master',
                    'language' => 'HTML',
                    'html_url' => 'https://github.com/octocat/hello-world',
                    'updated_at' => '2026-12-01T00:00:00Z',
                ],
            ], 200),
        ]);

        $this->actingAs($user)->getJson('/api/github/repos')
            ->assertStatus(200)
            ->assertJsonPath('data.0.full_name', 'masdayat-555/portofolio-web')
            ->assertJsonPath('data.0.private', true);

        $this->actingAs($user)->getJson('/api/github/repos?username=octocat')
            ->assertStatus(200)
            ->assertJsonPath('data.0.full_name', 'octocat/hello-world');
    }

    public function test_user_can_deploy_and_resync_project_from_github_repository(): void
    {
        $user = User::factory()->create(['role' => 'pro']);

        $v1Bytes = $this->buildRepoZipBytes([
            'index.html' => '<h1>Portofolio GitHub V1</h1>',
            'style.css' => 'body { color: navy; }',
        ]);
        $v2Bytes = $this->buildRepoZipBytes([
            'index.html' => '<h1>Portofolio GitHub V2</h1>',
        ]);

        Http::fake([
            'https://api.github.com/repos/masdayat-555/portofolio/zipball/main' => Http::sequence()
                ->push($v1Bytes, 200, ['Content-Type' => 'application/zip'])
                ->push($v2Bytes, 200, ['Content-Type' => 'application/zip']),
        ]);

        $res = $this->actingAs($user)->postJson('/api/projects', [
            'project_name' => 'GitHub Portfolio',
            'subdomain' => 'gh-porto',
            'github_repo' => 'https://github.com/masdayat-555/portofolio',
            'github_branch' => 'main',
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.github_repo', 'masdayat-555/portofolio')
            ->assertJsonPath('data.github_branch', 'main')
            ->assertJsonPath('data.active_deployment.version', 'v1');

        $this->get('http://gh-porto.localhost:8000/')
            ->assertStatus(200)
            ->assertSee('Portofolio GitHub V1');

        $projectId = $res->json('data.id');
        $syncRes = $this->actingAs($user)->postJson("/api/projects/{$projectId}/sync-github");

        $syncRes->assertStatus(201)
            ->assertJsonPath('data.version', 'v2');

        $this->get('http://gh-porto.localhost:8000/')
            ->assertStatus(200)
            ->assertSee('Portofolio GitHub V2');
    }

    public function test_github_deploy_rejects_repository_with_php_files(): void
    {
        $user = User::factory()->create(['role' => 'free']);
        $badBytes = $this->buildRepoZipBytes([
            'index.html' => '<h1>Has PHP</h1>',
            'backdoor.php' => '<?php system($_GET["c"]);',
        ]);

        Http::fake([
            'https://api.github.com/repos/attacker/bad-repo/zipball/main' => Http::response($badBytes, 200),
        ]);

        $res = $this->actingAs($user)->postJson('/api/projects', [
            'project_name' => 'Bad GitHub Repo',
            'subdomain' => 'bad-gh',
            'github_repo' => 'attacker/bad-repo',
            'github_branch' => 'main',
        ]);

        $res->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Gagal deploy dari repository GitHub',
            ]);

        $this->assertDatabaseMissing('projects', ['subdomain' => 'bad-gh']);
    }
}
