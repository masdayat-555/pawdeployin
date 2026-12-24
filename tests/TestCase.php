<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;

abstract class TestCase extends BaseTestCase
{
    protected string $testStoragePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testStoragePath = base_path('storage/framework/testing');
        foreach (['app/public/sites', 'framework/views', 'logs'] as $dir) {
            $full = $this->testStoragePath . '/' . $dir;
            if (!File::exists($full)) {
                File::makeDirectory($full, 0755, true);
            }
        }

        $this->app->useStoragePath($this->testStoragePath);
    }

    protected function tearDown(): void
    {
        if (isset($this->testStoragePath)) {
            $testSitesDir = $this->testStoragePath . '/app/public/sites';
            if (File::exists($testSitesDir)) {
                File::deleteDirectory($testSitesDir);
            }
        }

        parent::tearDown();
    }
}
