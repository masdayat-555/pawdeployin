<?php

namespace App\Services;

use App\Models\Project;
use Throwable;

class HostSyncService
{
    public const MARKER_START = '# BEGIN DEPLOYIN PAAS LOCAL DOMAINS';
    public const MARKER_END = '# END DEPLOYIN PAAS LOCAL DOMAINS';

    /**
     * Resolve the operating system hosts file path.
     */
    public function getHostsPath(?string $overridePath = null): string
    {
        if ($overridePath) {
            return $overridePath;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $windir = getenv('SystemRoot') ?: 'C:\\Windows';
            return rtrim($windir, '\\/') . '\\System32\\drivers\\etc\\hosts';
        }

        return '/etc/hosts';
    }

    /**
     * Collect all domains managed by DeployIn PaaS from the database.
     *
     * @return array<int, string>
     */
    public function getManagedDomains(): array
    {
        $domains = ['deployin.test'];

        $projects = Project::query()->select(['subdomain', 'custom_domain'])->get();

        foreach ($projects as $project) {
            if (!empty($project->subdomain)) {
                $domains[] = strtolower($project->subdomain) . '.deployin.test';
            }
            if (!empty($project->custom_domain)) {
                $custom = strtolower(trim($project->custom_domain));
                $domains[] = $custom;
            }
        }

        return array_values(array_unique($domains));
    }

    /**
     * Check whether a domain resolves locally (either .localhost or mapped in OS hosts file).
     */
    public function isDomainInHosts(?string $domain, ?string $hostsPath = null): bool
    {
        if (empty($domain)) {
            return false;
        }

        $domain = strtolower(trim($domain));

        if ($domain === 'localhost' || str_ends_with($domain, '.localhost')) {
            return true;
        }

        $path = $this->getHostsPath($hostsPath);
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }

        $content = @file_get_contents($path);
        if ($content === false) {
            return false;
        }

        $lines = preg_split('/\r\n|\r|\n/', $content);
        foreach ($lines as $line) {
            $clean = trim(preg_replace('/#.*$/', '', $line) ?? '');
            if ($clean === '') {
                continue;
            }

            $parts = preg_split('/\s+/', $clean);
            if (!$parts || count($parts) < 2) {
                continue;
            }

            $ip = $parts[0];
            if ($ip !== '127.0.0.1' && $ip !== '::1') {
                continue;
            }

            for ($i = 1; $i < count($parts); $i++) {
                if (strtolower($parts[$i]) === $domain) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Build updated hosts file content while preserving all existing entries.
     *
     * @param  array<int, string>  $domains
     */
    public function buildHostsContent(string $existingContent, array $domains, string $eol = PHP_EOL): string
    {
        $pattern = '/\r?\n?' . preg_quote(self::MARKER_START, '/') . '.*?' . preg_quote(self::MARKER_END, '/') . '\r?\n?/s';
        $stripped = preg_replace($pattern, '', $existingContent) ?? $existingContent;
        $stripped = rtrim($stripped);

        if (empty($domains)) {
            return $stripped . $eol;
        }

        $blockLines = [self::MARKER_START];
        foreach ($domains as $domain) {
            $blockLines[] = '127.0.0.1      ' . strtolower(trim($domain));
        }
        $blockLines[] = self::MARKER_END;

        $block = implode($eol, $blockLines);

        if ($stripped === '') {
            return $block . $eol;
        }

        return $stripped . $eol . $eol . $block . $eol;
    }

    /**
     * Attempt to write managed domains to the hosts file when writable.
     * Gracefully reports when elevated permissions are needed instead of throwing.
     */
    public function trySync(?string $hostsPath = null, bool $clean = false): array
    {
        $path = $this->getHostsPath($hostsPath);
        $domains = $clean ? [] : $this->getManagedDomains();

        if ($hostsPath === null && app()->environment('testing')) {
            return [
                'synced' => false,
                'needs_admin' => false,
                'domains' => $domains,
                'hosts_path' => $path,
            ];
        }

        $existing = is_file($path) ? (@file_get_contents($path) ?: '') : '';
        $eol = str_contains($existing, "\r\n") || PHP_OS_FAMILY === 'Windows' ? "\r\n" : "\n";
        $updated = $this->buildHostsContent($existing, $domains, $eol);

        try {
            $writable = is_file($path) ? is_writable($path) : is_writable(dirname($path));
            if (!$writable) {
                return [
                    'synced' => false,
                    'needs_admin' => true,
                    'domains' => $domains,
                    'hosts_path' => $path,
                ];
            }

            $written = @file_put_contents($path, $updated, LOCK_EX);
            if ($written === false) {
                return [
                    'synced' => false,
                    'needs_admin' => true,
                    'domains' => $domains,
                    'hosts_path' => $path,
                ];
            }

            // Flush DNS cache on Windows when updating the real system hosts file
            if ($hostsPath === null && PHP_OS_FAMILY === 'Windows') {
                @exec('ipconfig /flushdns > NUL 2>&1');
            }

            return [
                'synced' => true,
                'needs_admin' => false,
                'domains' => $domains,
                'hosts_path' => $path,
            ];
        } catch (Throwable) {
            return [
                'synced' => false,
                'needs_admin' => true,
                'domains' => $domains,
                'hosts_path' => $path,
            ];
        }
    }
}
