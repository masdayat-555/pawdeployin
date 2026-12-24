<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use App\Services\HostSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class SiteServingTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_existent_site_returns_404_html(): void
    {
        $response = $this->get('/sites/unknown-subdomain/');

        $response->assertStatus(404)
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('404 - Not Found')
            ->assertSee('unknown-subdomain');
    }

    public function test_subdomain_url_uses_path_routing_when_enabled(): void
    {
        config([
            'app.url' => 'https://masdayat.web.id',
            'app.deployin_site_path_mode' => true,
        ]);

        $project = new Project(['subdomain' => 'demo-site']);

        $this->assertSame('https://masdayat.web.id/sites/demo-site/', $project->subdomain_url);
        $this->assertSame($project->subdomain_url, $project->live_url);
        $this->assertTrue($project->subdomain_in_hosts);

        $customDomainProject = new Project(['subdomain' => 'custom-site', 'custom_domain' => 'www.example.test']);
        $this->assertSame('https://masdayat.web.id/sites/custom-site/', $customDomainProject->custom_domain_url);
        $this->assertSame($customDomainProject->subdomain_url, $customDomainProject->live_url);
        $this->assertTrue($customDomainProject->custom_domain_in_hosts);
    }

    public function test_production_frontend_routes_are_served_by_the_application(): void
    {
        $indexPath = public_path('app/index.html');
        $originalIndex = File::exists($indexPath) ? File::get($indexPath) : null;
        File::ensureDirectoryExists(dirname($indexPath));
        File::put($indexPath, '<h1>DeployIn frontend</h1>');

        try {
            $this->get('/')
                ->assertOk()
                ->assertSee('DeployIn frontend');

            $this->get('/login')
                ->assertOk()
                ->assertSee('DeployIn frontend');
        } finally {
            if ($originalIndex === null) {
                File::delete($indexPath);
            } else {
                File::put($indexPath, $originalIndex);
            }
        }
    }

    public function test_path_routing_is_enabled_by_default(): void
    {
        $this->assertTrue((bool) config('app.deployin_site_path_mode'));
    }

    public function test_suspended_site_returns_403_html(): void
    {
        $user = User::factory()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'project_name' => 'Bad Site',
            'subdomain' => 'bad-site',
            'status' => 'suspended',
        ]);

        $response = $this->get('/sites/bad-site/');

        $response->assertStatus(403)
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('403 - Situs Ditangguhkan')
            ->assertSee('SUSPENDED BY ADMIN')
            ->assertSee('bad-site');
    }

    public function test_active_site_serves_index_html(): void
    {
        $user = User::factory()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'project_name' => 'Good Site',
            'subdomain' => 'good-site',
            'status' => 'active',
        ]);

        $siteDir = storage_path('app/public/sites/good-site/current');
        File::makeDirectory($siteDir, 0755, true);
        file_put_contents($siteDir . '/index.html', '<!DOCTYPE html><html><body><h1>DeployIn Works!</h1></body></html>');

        $response = $this->get('/sites/good-site/');

        $response->assertStatus(200)
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('DeployIn Works!');
    }

    public function test_active_site_serves_css_file(): void
    {
        $user = User::factory()->create();
        $project = Project::create([
            'user_id' => $user->id,
            'project_name' => 'Styled Site',
            'subdomain' => 'styled-site',
            'status' => 'active',
        ]);

        $siteDir = storage_path('app/public/sites/styled-site/current/css');
        File::makeDirectory($siteDir, 0755, true);
        file_put_contents($siteDir . '/style.css', 'body { background-color: #000; }');

        $response = $this->get('/sites/styled-site/css/style.css');

        $response->assertStatus(200)
            ->assertHeader('Content-Type', 'text/css; charset=UTF-8')
            ->assertSee('background-color: #000');
    }

    public function test_site_can_be_served_via_localhost_and_deployin_test_subdomain_hosts(): void
    {
        $user = User::factory()->create();
        Project::create([
            'user_id' => $user->id,
            'project_name' => 'Domain Site',
            'subdomain' => 'portofolio',
            'status' => 'active',
        ]);

        $siteDir = storage_path('app/public/sites/portofolio/current');
        File::makeDirectory($siteDir, 0755, true);
        file_put_contents($siteDir . '/index.html', '<h1>Subdomain Host Works</h1>');

        $this->get('http://portofolio.localhost:8000/')
            ->assertStatus(200)
            ->assertSee('Subdomain Host Works');

        $this->get('http://portofolio.deployin.test:8000/')
            ->assertStatus(200)
            ->assertSee('Subdomain Host Works');
    }

    public function test_site_can_be_served_via_custom_domain_host(): void
    {
        $user = User::factory()->create(['role' => 'pro']);
        Project::create([
            'user_id' => $user->id,
            'project_name' => 'Custom Brand',
            'subdomain' => 'brand-aku',
            'custom_domain' => 'portofoliosaya.com',
            'status' => 'active',
        ]);

        $siteDir = storage_path('app/public/sites/brand-aku/current');
        File::makeDirectory($siteDir, 0755, true);
        file_put_contents($siteDir . '/index.html', '<h1>Custom Domain Live</h1>');

        $this->get('http://portofoliosaya.com:8000/')
            ->assertStatus(200)
            ->assertSee('Custom Domain Live');

        $this->get('http://www.portofoliosaya.com:8000/')
            ->assertStatus(200)
            ->assertSee('Custom Domain Live');
    }

    public function test_unregistered_custom_domain_returns_404_html(): void
    {
        $this->get('http://tidak-ada.com:8000/')
            ->assertStatus(404)
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('tidak-ada.com');
    }

    public function test_host_sync_service_preserves_existing_hosts_and_detects_mapped_domains(): void
    {
        $user = User::factory()->create(['role' => 'pro']);
        Project::create([
            'user_id' => $user->id,
            'project_name' => 'Site One',
            'subdomain' => 'siteone',
            'custom_domain' => 'customku.test',
            'status' => 'active',
        ]);

        $tempHosts = tempnam(sys_get_temp_dir(), 'deployin_hosts_');
        file_put_contents($tempHosts, "127.0.0.1      porto.test #laragon magic!\n");

        $service = app(HostSyncService::class);
        $res = $service->trySync($tempHosts);

        $this->assertTrue($res['synced']);
        $content = file_get_contents($tempHosts);
        $this->assertStringContainsString('127.0.0.1      porto.test #laragon magic!', $content);
        $this->assertStringContainsString('127.0.0.1      siteone.deployin.test', $content);
        $this->assertStringContainsString('127.0.0.1      customku.test', $content);

        $this->assertTrue($service->isDomainInHosts('siteone.deployin.test', $tempHosts));
        $this->assertTrue($service->isDomainInHosts('customku.test', $tempHosts));
        $this->assertTrue($service->isDomainInHosts('anything.localhost', $tempHosts));
        $this->assertFalse($service->isDomainInHosts('belumada.com', $tempHosts));

        @unlink($tempHosts);
    }
}
