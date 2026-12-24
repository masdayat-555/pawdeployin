<?php

namespace App\Services;

use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use ZipArchive;

class SiteDeploymentService
{
    /**
     * Forbidden file extensions.
     */
    protected array $forbiddenExtensions = [
        'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'phps',
        'exe', 'sh', 'bat', 'cmd', 'com', 'dll', 'vbs', 'msi',
        'cgi', 'pl', 'py', 'so', 'bin', 'bash',
    ];

    /**
     * Validate the uploaded ZIP archive.
     *
     * @throws Exception
     */
    public function validateZip(UploadedFile $file): void
    {
        $zip = new ZipArchive();
        $status = $zip->open($file->getRealPath());

        if ($status !== true) {
            throw new Exception('File ZIP tidak valid atau rusak.');
        }

        $hasIndexHtml = false;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $filename = $stat['name'];

            // Skip directory entries
            if (str_ends_with($filename, '/')) {
                continue;
            }

            // Check forbidden extensions
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (in_array($ext, $this->forbiddenExtensions, true)) {
                $zip->close();
                throw new Exception("File ZIP mengandung ekstensi terlarang (.{$ext}). Hanya file statis (HTML, CSS, JS, media) yang diizinkan.");
            }

            // Check for index.html (at root or inside subfolder)
            if (strtolower(basename($filename)) === 'index.html') {
                $hasIndexHtml = true;
            }
        }

        $zip->close();

        if (!$hasIndexHtml) {
            throw new Exception('File ZIP harus memiliki file index.html.');
        }
    }

    /**
     * Extract the ZIP archive to the version directory and update current.
     *
     * @throws Exception
     */
    public function extractZip(UploadedFile $file, string $subdomain, string $version): string
    {
        $this->validateZip($file);

        $siteBaseDir = storage_path('app/public/sites/' . $subdomain);
        $versionDir = $siteBaseDir . '/' . $version;

        if (File::exists($versionDir)) {
            File::deleteDirectory($versionDir);
        }
        File::makeDirectory($versionDir, 0755, true);

        $zip = new ZipArchive();
        if ($zip->open($file->getRealPath()) !== true) {
            throw new Exception('Gagal membuka file ZIP untuk ekstraksi.');
        }

        $zip->extractTo($versionDir);
        $zip->close();

        // If root has no index.html, check if wrapped in single root folder
        $this->normalizeFolderStructure($versionDir);

        // Point current directory to this version
        $this->syncCurrent($subdomain, $version);

        return 'sites/' . $subdomain . '/' . $version;
    }

    /**
     * Deploy a single standalone HTML file directly as index.html.
     *
     * @throws Exception
     */
    public function deployHtmlFile(UploadedFile $file, string $subdomain, string $version): string
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['html', 'htm'], true)) {
            throw new Exception('File harus berekstensi .html atau .htm.');
        }

        $versionDir = storage_path('app/public/sites/' . $subdomain . '/' . $version);
        if (File::exists($versionDir)) {
            File::deleteDirectory($versionDir);
        }
        File::makeDirectory($versionDir, 0755, true);

        $targetName = 'index.html';
        $file->move($versionDir, $targetName);

        $this->syncCurrent($subdomain, $version);

        return 'sites/' . $subdomain . '/' . $version;
    }

    /**
     * Deploy multiple loose static files (HTML, CSS, JS, images).
     *
     * @param  array<int, UploadedFile>  $files
     * @throws Exception
     */
    public function deployMultipleFiles(array $files, string $subdomain, string $version): string
    {
        if (empty($files)) {
            throw new Exception('Minimal 1 file statis harus diunggah.');
        }

        $hasIndexHtml = false;
        $firstHtmlName = null;

        foreach ($files as $file) {
            $originalName = basename($file->getClientOriginalName());
            $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

            if (in_array($ext, $this->forbiddenExtensions, true) || $ext === 'zip') {
                throw new Exception("File '{$originalName}' tidak diizinkan dalam unggahan multi-file. Hanya file statis (HTML, CSS, JS, gambar) yang diperbolehkan.");
            }

            if (strtolower($originalName) === 'index.html') {
                $hasIndexHtml = true;
            } elseif ($firstHtmlName === null && in_array($ext, ['html', 'htm'], true)) {
                $firstHtmlName = $originalName;
            }
        }

        if (!$hasIndexHtml && $firstHtmlName === null) {
            throw new Exception('Unggahan harus menyertakan minimal satu file .html (misalnya index.html).');
        }

        $versionDir = storage_path('app/public/sites/' . $subdomain . '/' . $version);
        if (File::exists($versionDir)) {
            File::deleteDirectory($versionDir);
        }
        File::makeDirectory($versionDir, 0755, true);

        foreach ($files as $file) {
            $safeName = basename($file->getClientOriginalName());
            $file->move($versionDir, $safeName);
        }

        // If user uploaded a single named HTML like portfolio.html without index.html,
        // copy it as index.html so the root URL works immediately too.
        if (!$hasIndexHtml && $firstHtmlName !== null) {
            File::copy(
                $versionDir . DIRECTORY_SEPARATOR . $firstHtmlName,
                $versionDir . DIRECTORY_SEPARATOR . 'index.html'
            );
        }

        $this->syncCurrent($subdomain, $version);

        return 'sites/' . $subdomain . '/' . $version;
    }

    /**
     * Validate and deploy static site files from a local directory (e.g. cloned/extracted GitHub repo).
     *
     * @return array{file_path: string, bytes: int}
     *
     * @throws Exception
     */
    public function deployFromDirectory(
        string $sourceDir,
        string $subdomain,
        string $version,
        ?string $rootSubdir = null,
        ?int $maxSizeBytes = null
    ): array {
        if (!File::isDirectory($sourceDir)) {
            throw new Exception('Direktori sumber repository tidak ditemukan.');
        }

        $realBase = realpath($sourceDir);
        if (!$realBase) {
            throw new Exception('Gagal memverifikasi direktori repository.');
        }

        // Remove VCS directories before validation & deployment
        foreach (['.git', '.github'] as $vcsDir) {
            $vcsPath = $realBase . DIRECTORY_SEPARATOR . $vcsDir;
            if (File::isDirectory($vcsPath)) {
                File::deleteDirectory($vcsPath);
            }
        }

        $targetDir = $realBase;
        $cleanedSubdir = trim(str_replace('\\', '/', (string) $rootSubdir), '/.');

        if ($cleanedSubdir !== '') {
            if (str_contains($cleanedSubdir, '..')) {
                throw new Exception('Path subfolder repository tidak valid.');
            }
            $candidate = $realBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanedSubdir);
            $realCandidate = realpath($candidate);
            if (!$realCandidate || !str_starts_with($realCandidate, $realBase) || !File::isDirectory($realCandidate)) {
                throw new Exception("Subfolder '{$cleanedSubdir}' tidak ditemukan di dalam repository.");
            }
            $targetDir = $realCandidate;
        } elseif (!File::exists($targetDir . DIRECTORY_SEPARATOR . 'index.html')) {
            // Auto-detect common static build folders if root has no index.html
            foreach (['dist', 'public', 'build', 'docs'] as $commonDir) {
                $candidate = $realBase . DIRECTORY_SEPARATOR . $commonDir;
                if (File::isDirectory($candidate) && File::exists($candidate . DIRECTORY_SEPARATOR . 'index.html')) {
                    $targetDir = $candidate;
                    break;
                }
            }
        }

        if (!File::exists($targetDir . DIRECTORY_SEPARATOR . 'index.html')) {
            throw new Exception('Repository tidak memiliki file index.html di root (maupun di folder dist/public/build/docs).');
        }

        $totalBytes = 0;
        foreach (File::allFiles($targetDir) as $file) {
            $ext = strtolower($file->getExtension());
            if (in_array($ext, $this->forbiddenExtensions, true)) {
                throw new Exception("Repository mengandung file berisiko (.{$ext}: {$file->getFilename()}). Hanya file statis (HTML, CSS, JS, aset) yang diizinkan.");
            }
            $totalBytes += $file->getSize();
        }

        if ($maxSizeBytes !== null && $totalBytes > $maxSizeBytes) {
            $maxMb = round($maxSizeBytes / (1024 * 1024), 1);
            throw new Exception("Total ukuran file repository melebihi batas kuota {$maxMb} MB.");
        }

        $versionDir = storage_path('app/public/sites/' . $subdomain . '/' . $version);
        if (File::exists($versionDir)) {
            File::deleteDirectory($versionDir);
        }
        File::makeDirectory($versionDir, 0755, true);
        File::copyDirectory($targetDir, $versionDir);

        $this->syncCurrent($subdomain, $version);

        return [
            'file_path' => 'sites/' . $subdomain . '/' . $version,
            'bytes' => $totalBytes,
        ];
    }

    /**
     * If the zip contained a single wrapper folder, promote its contents to version root.
     */
    protected function normalizeFolderStructure(string $versionDir): void
    {
        $rootIndex = $versionDir . DIRECTORY_SEPARATOR . 'index.html';
        if (File::exists($rootIndex)) {
            return;
        }

        $items = File::directories($versionDir);
        $files = File::files($versionDir);

        if (count($items) === 1 && count($files) === 0) {
            $subFolder = $items[0];
            if (File::exists($subFolder . DIRECTORY_SEPARATOR . 'index.html')) {
                // Move everything from subfolder to versionDir
                foreach (File::allFiles($subFolder) as $file) {
                    $relPath = substr($file->getPathname(), strlen($subFolder) + 1);
                    $destPath = $versionDir . DIRECTORY_SEPARATOR . $relPath;
                    File::ensureDirectoryExists(dirname($destPath));
                    File::move($file->getPathname(), $destPath);
                }
                File::deleteDirectory($subFolder);
            }
        }
    }

    /**
     * Sync the 'current' directory to point to the active version.
     */
    public function syncCurrent(string $subdomain, string $version): void
    {
        $siteBaseDir = storage_path('app/public/sites/' . $subdomain);
        $versionDir = $siteBaseDir . '/' . $version;
        $currentDir = $siteBaseDir . '/current';

        if (!File::exists($versionDir)) {
            throw new Exception("Direktori versi {$version} tidak ditemukan.");
        }

        // Delete existing current link or folder
        if (is_link($currentDir)) {
            @unlink($currentDir);
        } elseif (File::isDirectory($currentDir)) {
            File::deleteDirectory($currentDir);
        }

        // Attempt symlink, fallback to recursive copy if symlink fails (e.g. Windows non-admin)
        $symlinkCreated = false;
        try {
            if (function_exists('symlink')) {
                $symlinkCreated = @symlink($versionDir, $currentDir);
            }
        } catch (\Throwable) {
            $symlinkCreated = false;
        }

        if (!$symlinkCreated && !File::exists($currentDir)) {
            File::copyDirectory($versionDir, $currentDir);
        }
    }

    /**
     * Delete entire site folder from storage.
     */
    public function deleteSite(string $subdomain): void
    {
        $siteBaseDir = storage_path('app/public/sites/' . $subdomain);
        if (File::isDirectory($siteBaseDir)) {
            File::deleteDirectory($siteBaseDir);
        }
    }

    /**
     * Format bytes to readable size string (e.g. 2.4 MB).
     */
    public function formatFileSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        } elseif ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }
}
