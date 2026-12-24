<?php

namespace App\Console\Commands;

use App\Services\HostSyncService;
use Illuminate\Console\Command;

class SyncHostsCommand extends Command
{
    protected $signature = 'deployin:sync-hosts
        {--domain= : Set DEPLOYIN_BASE_DOMAIN in .env (e.g. deployin.test or localhost)}
        {--clean : Remove DeployIn entries from the hosts file}';

    protected $description = 'Sinkronkan domain lokal (*.deployin.test dan custom domain) ke file hosts sistem';

    public function handle(HostSyncService $hostSync): int
    {
        $domainOption = $this->option('domain');
        if (is_string($domainOption) && $domainOption !== '') {
            $this->updateEnvBaseDomain(strtolower(trim($domainOption)));
            $this->info("DEPLOYIN_BASE_DOMAIN diperbarui menjadi: {$domainOption}");
        }

        $clean = (bool) $this->option('clean');
        $result = $hostSync->trySync(null, $clean);

        if (!$result['synced']) {
            $this->warn('Tidak dapat menulis ke file hosts sistem (butuh hak Administrator).');
            $this->line('Path hosts: ' . $result['hosts_path']);
            $this->line('Jalankan sync_hosts.bat sebagai Administrator atau tambahkan baris berikut ke hosts:');
            foreach ($result['domains'] as $domain) {
                $this->line("127.0.0.1      {$domain}");
            }

            return self::FAILURE;
        }

        if ($clean) {
            $this->info('Entri domain DeployIn berhasil dibersihkan dari: ' . $result['hosts_path']);
            return self::SUCCESS;
        }

        $this->info('Berhasil menyinkronkan ' . count($result['domains']) . ' domain lokal ke: ' . $result['hosts_path']);
        foreach ($result['domains'] as $domain) {
            $this->line("  - http://{$domain}:8000/");
        }

        return self::SUCCESS;
    }

    protected function updateEnvBaseDomain(string $domain): void
    {
        $envPath = base_path('.env');
        if (!is_file($envPath) || !is_writable($envPath)) {
            return;
        }

        $content = file_get_contents($envPath);
        if ($content === false) {
            return;
        }

        if (preg_match('/^DEPLOYIN_BASE_DOMAIN=.*$/m', $content)) {
            $updated = preg_replace('/^DEPLOYIN_BASE_DOMAIN=.*$/m', "DEPLOYIN_BASE_DOMAIN={$domain}", $content);
        } else {
            $updated = rtrim($content) . PHP_EOL . "DEPLOYIN_BASE_DOMAIN={$domain}" . PHP_EOL;
        }

        if ($updated !== null) {
            file_put_contents($envPath, $updated);
        }
    }
}
