<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

class ProjectTest extends TestCase
{
    use RefreshDatabase;

    protected function createZip(array $files = ['index.html' => '<h1>DeployIn Test Site</h1>']): UploadedFile
    {
        $temp = tempnam(sys_get_temp_dir(), 'test_site_') . '.zip';
        $zip = new ZipArchive();
        $zip->open($temp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return new UploadedFile($temp, 'test_site.zip', 'application/zip', null, true);
    }

    public function test_user_can_create_project_with_valid_zip(): void
    {
        $user = User::factory()->create(['role' => 'free']);
        $zip = $this->createZip([
            'index.html' => '<!DOCTYPE html><html><body><h1>My Portfolio</h1></body></html>',
            'style.css' => 'body { color: blue; }',
        ]);

        $response = $this->actingAs($user)->postJson('/api/projects', [
            'project_name' => 'Web Portofolio',
            'subdomain' => 'portofolio',
            'file' => $zip,
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'message' => 'Project berhasil dibuat dan dideploy.',
                'data' => [
                    'project_name' => 'Web Portofolio',
                    'subdomain' => 'portofolio',
                    'status' => 'active',
                    'active_deployment' => [
                        'version' => 'v1',
                        'is_active' => true,
                    ],
                ],
            ]);

        $this->assertDatabaseHas('projects', [
            'subdomain' => 'portofolio',
            'user_id' => $user->id,
        ]);

        $this->assertDatabaseHas('deployments', [
            'version' => 'v1',
            'is_active' => true,
        ]);

        $this->assertFileExists(storage_path('app/public/sites/portofolio/v1/index.html'));
    }

    public function test_project_creation_rejects_missing_index_html(): void
    {
        $user = User::factory()->create(['role' => 'free']);
        $zip = $this->createZip([
            'about.html' => '<h1>No Index Here</h1>',
            'style.css' => 'body { color: red; }',
        ]);

        $response = $this->actingAs($user)->postJson('/api/projects', [
            'project_name' => 'Web Without Index',
            'subdomain' => 'no-index',
            'file' => $zip,
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Validasi file gagal',
            ]);

        $this->assertDatabaseMissing('projects', ['subdomain' => 'no-index']);
    }

    public function test_project_creation_rejects_malicious_php_files(): void
    {
        $user = User::factory()->create(['role' => 'free']);
        $zip = $this->createZip([
            'index.html' => '<h1>Safe Site</h1>',
            'shell.php' => '<?php echo "bad file"; ?>',
        ]);

        $response = $this->actingAs($user)->postJson('/api/projects', [
            'project_name' => 'Hacker Site',
            'subdomain' => 'hacker-site',
            'file' => $zip,
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Validasi file gagal',
            ]);

        $this->assertDatabaseMissing('projects', ['subdomain' => 'hacker-site']);
    }

    public function test_free_user_project_quota_limit(): void
    {
        $user = User::factory()->create(['role' => 'free']);

        // Create 3 projects (max for free user)
        for ($i = 1; $i <= 3; $i++) {
            Project::create([
                'user_id' => $user->id,
                'project_name' => "Project {$i}",
                'subdomain' => "project-{$i}",
                'status' => 'active',
            ]);
        }

        $zip = $this->createZip();
        $response = $this->actingAs($user)->postJson('/api/projects', [
            'project_name' => 'Project 4',
            'subdomain' => 'project-4',
            'file' => $zip,
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
            ]);

        $this->assertDatabaseMissing('projects', ['subdomain' => 'project-4']);
    }

    public function test_user_can_list_own_projects(): void
    {
        $user = User::factory()->create(['role' => 'free']);
        $project = Project::create([
            'user_id' => $user->id,
            'project_name' => 'Portofolio Saya',
            'subdomain' => 'mysite',
            'status' => 'active',
        ]);

        $project->deployments()->create([
            'version' => 'v1',
            'file_path' => 'sites/mysite/v1',
            'file_size' => '1.5 MB',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->getJson('/api/projects');

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    [
                        'id' => $project->id,
                        'project_name' => 'Portofolio Saya',
                        'subdomain' => 'mysite',
                        'active_deployment' => [
                            'version' => 'v1',
                            'file_size' => '1.5 MB',
                        ],
                    ],
                ],
            ]);
    }

    public function test_user_can_deploy_new_version(): void
    {
        $user = User::factory()->create(['role' => 'free']);
        $zip1 = $this->createZip(['index.html' => '<h1>Version 1</h1>']);

        $res1 = $this->actingAs($user)->postJson('/api/projects', [
            'project_name' => 'Versioned Site',
            'subdomain' => 'version-test',
            'file' => $zip1,
        ]);
        $projectId = $res1->json('data.id');

        $zip2 = $this->createZip(['index.html' => '<h1>Version 2 Updated</h1>']);
        $res2 = $this->actingAs($user)->postJson("/api/projects/{$projectId}/deploy", [
            'file' => $zip2,
        ]);

        $res2->assertStatus(201)
            ->assertJson([
                'success' => true,
                'message' => 'Versi baru berhasil di-deploy.',
                'data' => [
                    'version' => 'v2',
                    'is_active' => true,
                ],
            ]);

        $this->assertDatabaseHas('deployments', [
            'project_id' => $projectId,
            'version' => 'v1',
            'is_active' => false,
        ]);

        $this->assertDatabaseHas('deployments', [
            'project_id' => $projectId,
            'version' => 'v2',
            'is_active' => true,
        ]);
    }

    public function test_user_can_rollback_to_older_version(): void
    {
        $user = User::factory()->create(['role' => 'free']);
        $project = Project::create([
            'user_id' => $user->id,
            'project_name' => 'Rollback App',
            'subdomain' => 'rollback-test',
            'status' => 'active',
        ]);

        // Create folder structures
        $v1Dir = storage_path('app/public/sites/rollback-test/v1');
        $v2Dir = storage_path('app/public/sites/rollback-test/v2');
        File::makeDirectory($v1Dir, 0755, true);
        File::makeDirectory($v2Dir, 0755, true);
        file_put_contents($v1Dir . '/index.html', '<h1>V1 File</h1>');
        file_put_contents($v2Dir . '/index.html', '<h1>V2 File</h1>');

        $dep1 = $project->deployments()->create([
            'version' => 'v1',
            'file_path' => 'sites/rollback-test/v1',
            'file_size' => '1.0 MB',
            'is_active' => false,
        ]);

        $dep2 = $project->deployments()->create([
            'version' => 'v2',
            'file_path' => 'sites/rollback-test/v2',
            'file_size' => '1.2 MB',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->postJson("/api/projects/{$project->id}/rollback/{$dep1->id}");

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Berhasil rollback ke versi v1.',
                'data' => [
                    'active_version' => 'v1',
                    'deployment_id' => $dep1->id,
                ],
            ]);

        $this->assertTrue($dep1->fresh()->is_active);
        $this->assertFalse($dep2->fresh()->is_active);
    }

    public function test_custom_domain_permissions(): void
    {
        $freeUser = User::factory()->create(['role' => 'free']);
        $proUser = User::factory()->create(['role' => 'pro']);

        $freeProject = Project::create([
            'user_id' => $freeUser->id,
            'project_name' => 'Free Site',
            'subdomain' => 'free-site',
        ]);

        $proProject = Project::create([
            'user_id' => $proUser->id,
            'project_name' => 'Pro Site',
            'subdomain' => 'pro-site',
        ]);

        // Free user forbidden
        $resFree = $this->actingAs($freeUser)->putJson("/api/projects/{$freeProject->id}/custom-domain", [
            'custom_domain' => 'mybrand.com',
        ]);
        $resFree->assertStatus(403)
            ->assertJson([
                'success' => false,
                'message' => 'Upgrade ke Pro untuk menggunakan Custom Domain.',
            ]);

        // Pro user allowed
        $resPro = $this->actingAs($proUser)->putJson("/api/projects/{$proProject->id}/custom-domain", [
            'custom_domain' => 'probrand.com',
        ]);
        $resPro->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'custom_domain' => 'probrand.com',
                ],
            ]);

        $this->assertEquals('probrand.com', $proProject->fresh()->custom_domain);
    }

    public function test_custom_domain_is_a_path_based_demo_in_production_mode(): void
    {
        config([
            'app.url' => 'https://masdayat.web.id',
            'app.deployin_site_path_mode' => true,
        ]);

        $user = User::factory()->create(['role' => 'pro']);
        $project = Project::create([
            'user_id' => $user->id,
            'project_name' => 'Production Site',
            'subdomain' => 'production-site',
        ]);

        $this->mock(\App\Services\HostSyncService::class, function ($mock): void {
            $mock->shouldNotReceive('trySync');
        });

        $this->actingAs($user)
            ->putJson("/api/projects/{$project->id}/custom-domain", [
                'custom_domain' => 'portfolio.example',
            ])
            ->assertOk()
            ->assertJsonPath('data.custom_domain_url', 'https://masdayat.web.id/sites/production-site/')
            ->assertJsonPath('data.custom_domain_in_hosts', true)
            ->assertJsonPath('data.hosts_synced', false)
            ->assertJsonPath('data.hosts_entry', null);
    }

    public function test_user_can_delete_project(): void
    {
        $user = User::factory()->create(['role' => 'free']);
        $zip = $this->createZip();

        $createRes = $this->actingAs($user)->postJson('/api/projects', [
            'project_name' => 'To Delete',
            'subdomain' => 'delete-me',
            'file' => $zip,
        ]);
        $projectId = $createRes->json('data.id');

        $this->assertFileExists(storage_path('app/public/sites/delete-me/v1/index.html'));

        $delRes = $this->actingAs($user)->deleteJson("/api/projects/{$projectId}");

        $delRes->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Project dan seluruh file statis berhasil dihapus.',
            ]);

        $this->assertDatabaseMissing('projects', ['id' => $projectId]);
        $this->assertFileDoesNotExist(storage_path('app/public/sites/delete-me'));
    }

    public function test_user_can_create_project_by_uploading_single_html_file(): void
    {
        $user = User::factory()->create(['role' => 'free']);
        $htmlFile = UploadedFile::fake()->createWithContent(
            'portofolio.html',
            '<!DOCTYPE html><html><body><h1>Halo HTML Langsung!</h1></body></html>'
        );

        $response = $this->actingAs($user)->postJson('/api/projects', [
            'project_name' => 'HTML Langsung',
            'subdomain' => 'html-langsung',
            'file' => $htmlFile,
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'data' => [
                    'subdomain' => 'html-langsung',
                    'active_deployment' => [
                        'version' => 'v1',
                        'is_active' => true,
                    ],
                ],
            ]);

        $this->assertFileExists(storage_path('app/public/sites/html-langsung/v1/index.html'));
        $this->get('http://html-langsung.localhost:8000/')
            ->assertStatus(200)
            ->assertSee('Halo HTML Langsung!');
    }

    public function test_user_can_deploy_multiple_static_files_and_reject_php(): void
    {
        $user = User::factory()->create(['role' => 'free']);
        $html = UploadedFile::fake()->createWithContent('index.html', '<h1>Multi File</h1>');
        $css = UploadedFile::fake()->createWithContent('style.css', 'body { color: green; }');

        $res = $this->actingAs($user)->post('/api/projects', [
            'project_name' => 'Multi Static',
            'subdomain' => 'multi-static',
            'files' => [$html, $css],
        ], ['Accept' => 'application/json']);

        $res->assertStatus(201);
        $this->assertFileExists(storage_path('app/public/sites/multi-static/v1/index.html'));
        $this->assertFileExists(storage_path('app/public/sites/multi-static/v1/style.css'));

        $projectId = $res->json('data.id');
        $badPhp = UploadedFile::fake()->createWithContent('evil.php', '<?php phpinfo();');
        $validHtml = UploadedFile::fake()->createWithContent('index.html', '<h1>V2</h1>');

        $badRes = $this->actingAs($user)->post("/api/projects/{$projectId}/deploy", [
            'files' => [$validHtml, $badPhp],
        ], ['Accept' => 'application/json']);

        $badRes->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Validasi file gagal',
            ]);
    }
}
