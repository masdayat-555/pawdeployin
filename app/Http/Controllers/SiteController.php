<?php

namespace App\Http\Controllers;

use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\Response;

class SiteController extends Controller
{
    /**
     * Common MIME types map.
     */
    protected array $mimeTypes = [
        'html' => 'text/html; charset=UTF-8',
        'htm'  => 'text/html; charset=UTF-8',
        'css'  => 'text/css; charset=UTF-8',
        'js'   => 'application/javascript; charset=UTF-8',
        'mjs'  => 'application/javascript; charset=UTF-8',
        'json' => 'application/json',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif'  => 'image/gif',
        'svg'  => 'image/svg+xml',
        'webp' => 'image/webp',
        'ico'  => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2'=> 'font/woff2',
        'ttf'  => 'font/ttf',
        'otf'  => 'font/otf',
        'pdf'  => 'application/pdf',
        'txt'  => 'text/plain; charset=UTF-8',
        'map'  => 'application/json',
    ];

    /**
     * Route incoming web requests based on the HTTP Host header.
     * Supports platform hosts, *.localhost, *.deployin.test, and custom domains.
     */
    public function handleRequest(Request $request, ?string $path = null): Response
    {
        $host = strtolower($request->getHost());
        $baseDomain = strtolower((string) config('app.deployin_base_domain', 'localhost'));

        $platformHosts = array_unique(array_filter([
            'localhost',
            '127.0.0.1',
            $baseDomain,
            "www.{$baseDomain}",
            'deployin.test',
            'api.deployin.test',
        ]));

        if (in_array($host, $platformHosts, true)) {
            $frontendPath = public_path('app/index.html');
            if (config('app.deployin_frontend_enabled') && File::isFile($frontendPath)) {
                if ($path && pathinfo($path, PATHINFO_EXTENSION)) {
                    abort(404);
                }

                return response(File::get($frontendPath), 200, [
                    'Content-Type' => 'text/html; charset=UTF-8',
                ]);
            }

            if (empty(trim($path ?? '', '/'))) {
                return response()->json([
                    'name' => 'DeployIn PaaS Engine',
                    'status' => 'healthy',
                    'version' => '1.0.0',
                    'api_base' => url('/api'),
                    'site_domain' => Project::siteDomainSuffix(),
                ]);
            }

            abort(404);
        }

        // Check platform subdomain suffixes
        $suffixes = array_unique(array_filter([
            '.localhost',
            '.deployin.test',
            '.deployin.local',
            ".{$baseDomain}",
        ]));

        foreach ($suffixes as $suffix) {
            if (str_ends_with($host, $suffix)) {
                $subdomain = substr($host, 0, -strlen($suffix));
                if (!empty($subdomain) && !str_contains($subdomain, '.')) {
                    return $this->serve($request, $subdomain, $path);
                }
            }
        }

        // Check registered custom domain (with or without leading www.)
        $candidates = [$host];
        if (str_starts_with($host, 'www.')) {
            $candidates[] = substr($host, 4);
        }

        $project = Project::whereIn(DB::raw('LOWER(custom_domain)'), $candidates)->first();
        if ($project) {
            return $this->serve($request, $project->subdomain, $path);
        }

        return response(
            $this->renderNotFoundHtml($host, "Domain '{$host}' belum terhubung ke project mana pun di DeployIn PaaS."),
            404,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }

    /**
     * Serve static files for a deployed project.
     */
    public function serve(Request $request, string $subdomain, ?string $path = null): Response
    {
        // 1. Find project
        $project = Project::where('subdomain', $subdomain)->first();

        if (!$project) {
            return response(
                $this->renderNotFoundHtml($subdomain),
                404,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        }

        // 2. Check suspension
        if ($project->status === 'suspended') {
            return response(
                $this->renderSuspendedHtml($subdomain),
                403,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        }

        // 3. Resolve file location
        $siteDir = storage_path("app/public/sites/{$subdomain}/current");

        // Fallback to active deployment version path if current folder/symlink isn't populated
        if (!File::exists($siteDir)) {
            $active = $project->activeDeployment;
            if ($active && File::exists(storage_path("app/public/sites/{$subdomain}/{$active->version}"))) {
                $siteDir = storage_path("app/public/sites/{$subdomain}/{$active->version}");
            }
        }

        if (!File::exists($siteDir)) {
            return response(
                $this->renderNotFoundHtml($subdomain, 'File website belum tersedia.'),
                404,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        }

        $relativePath = trim($path ?? '', '/');

        if (empty($relativePath)) {
            $relativePath = 'index.html';
        }

        $targetFile = $siteDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

        // Security check: ensure path traversal is prevented
        $realSiteDir = realpath($siteDir);
        $realTarget = realpath($targetFile);

        if ($realTarget && str_starts_with($realTarget, $realSiteDir) && is_file($realTarget)) {
            return $this->sendFileResponse($realTarget);
        }

        // If directory requested, check for index.html inside it
        if (is_dir($targetFile) && file_exists($targetFile . DIRECTORY_SEPARATOR . 'index.html')) {
            return $this->sendFileResponse($targetFile . DIRECTORY_SEPARATOR . 'index.html');
        }

        // Clean URL support: check if $targetFile . '.html' exists
        if (file_exists($targetFile . '.html')) {
            return $this->sendFileResponse($targetFile . '.html');
        }

        // SPA fallback: if requested path has no file extension, serve root index.html
        if (!pathinfo($relativePath, PATHINFO_EXTENSION) && file_exists($siteDir . DIRECTORY_SEPARATOR . 'index.html')) {
            return $this->sendFileResponse($siteDir . DIRECTORY_SEPARATOR . 'index.html');
        }

        return response(
            $this->renderNotFoundHtml($subdomain, "File '{$relativePath}' tidak ditemukan pada situs ini."),
            404,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }

    /**
     * Send file response with correct content type and CORS headers.
     */
    protected function sendFileResponse(string $filePath): Response
    {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $contentType = $this->mimeTypes[$ext] ?? File::mimeType($filePath) ?? 'application/octet-stream';

        return response(file_get_contents($filePath), 200, [
            'Content-Type' => $contentType,
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /**
     * HTML template for 403 Suspended page.
     */
    protected function renderSuspendedHtml(string $subdomain): string
    {
        $safeSubdomain = e($subdomain);

        return <<<HTML
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>403 - Situs Ditangguhkan</title>
  <style>
    body {
      font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
      display: flex;
      align-items: center;
      justify-content: center;
      min-height: 100vh;
      margin: 0;
      background: #0f172a;
      color: #f8fafc;
      padding: 1.5rem;
      box-sizing: border-box;
    }
    .card {
      background: #1e293b;
      padding: 2.5rem;
      border-radius: 1rem;
      border: 1px solid #ef4444;
      text-align: center;
      max-width: 480px;
      width: 100%;
      box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.5);
    }
    .badge {
      display: inline-block;
      padding: 0.35rem 0.85rem;
      background: rgba(239, 68, 68, 0.15);
      color: #f87171;
      border-radius: 9999px;
      font-weight: 700;
      font-size: 0.8rem;
      letter-spacing: 0.05em;
      margin-bottom: 1rem;
      border: 1px solid rgba(239, 68, 68, 0.3);
    }
    h1 {
      color: #f87171;
      margin: 0 0 0.75rem 0;
      font-size: 1.5rem;
    }
    p {
      color: #94a3b8;
      line-height: 1.6;
      margin: 0 0 1.5rem 0;
      font-size: 0.95rem;
    }
    .subdomain-tag {
      background: #334155;
      padding: 0.2rem 0.5rem;
      border-radius: 0.25rem;
      color: #e2e8f0;
      font-family: monospace;
    }
    .footer {
      font-size: 0.8rem;
      color: #64748b;
    }
  </style>
</head>
<body>
  <div class="card">
    <div class="badge">SUSPENDED BY ADMIN</div>
    <h1>Situs Ini Ditangguhkan</h1>
    <p>Situs <span class="subdomain-tag">{$safeSubdomain}</span> telah ditangguhkan sementara oleh administrator DeployIn PaaS karena melanggar kebijakan atau dalam masa peninjauan moderasi.</p>
    <div class="footer">DeployIn PaaS Moderation System</div>
  </div>
</body>
</html>
HTML;
    }

    /**
     * HTML template for 404 Not Found page.
     */
    protected function renderNotFoundHtml(string $subdomain, ?string $reason = null): string
    {
        $safeMessage = e($reason ?? "Situs dengan subdomain '{$subdomain}' tidak ditemukan atau belum pernah dideploy di DeployIn PaaS.");

        return <<<HTML
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>404 - Situs Tidak Ditemukan</title>
  <style>
    body {
      font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
      display: flex;
      align-items: center;
      justify-content: center;
      min-height: 100vh;
      margin: 0;
      background: #0f172a;
      color: #f8fafc;
      padding: 1.5rem;
      box-sizing: border-box;
    }
    .card {
      background: #1e293b;
      padding: 2.5rem;
      border-radius: 1rem;
      border: 1px solid #334155;
      text-align: center;
      max-width: 480px;
      width: 100%;
      box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.5);
    }
    h1 {
      color: #38bdf8;
      margin: 0 0 0.75rem 0;
      font-size: 1.5rem;
    }
    p {
      color: #94a3b8;
      line-height: 1.6;
      margin: 0 0 1.5rem 0;
      font-size: 0.95rem;
    }
    .footer {
      font-size: 0.8rem;
      color: #64748b;
    }
  </style>
</head>
<body>
  <div class="card">
    <h1>404 - Not Found</h1>
    <p>{$safeMessage}</p>
    <div class="footer">DeployIn PaaS Engine</div>
  </div>
</body>
</html>
HTML;
    }
}
