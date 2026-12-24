<?php

namespace App\Models;

use App\Services\HostSyncService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Project extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'project_name',
        'subdomain',
        'custom_domain',
        'github_repo',
        'github_branch',
        'github_root_dir',
        'status',
    ];

    protected $appends = [
        'live_url',
        'subdomain_url',
        'custom_domain_url',
        'subdomain_in_hosts',
        'custom_domain_in_hosts',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class)->orderBy('id', 'desc');
    }

    public function activeDeployment(): HasOne
    {
        return $this->hasOne(Deployment::class)->where('is_active', true);
    }

    public static function portSuffix(): string
    {
        $port = (string) config('app.deployin_site_port', '8000');
        return ($port !== '' && $port !== '80' && $port !== '443') ? ":{$port}" : '';
    }

    public static function siteDomainSuffix(): string
    {
        $baseDomain = config('app.deployin_base_domain', 'localhost');
        return "{$baseDomain}" . self::portSuffix();
    }

    public function getSubdomainUrlAttribute(): string
    {
        if (config('app.deployin_site_path_mode')) {
            return rtrim((string) config('app.url'), '/') . '/sites/' . rawurlencode($this->subdomain) . '/';
        }

        return 'http://' . $this->subdomain . '.' . self::siteDomainSuffix() . '/';
    }

    public function getCustomDomainUrlAttribute(): ?string
    {
        if (empty($this->custom_domain)) {
            return null;
        }

        if (config('app.deployin_site_path_mode')) {
            return $this->subdomain_url;
        }

        return 'http://' . strtolower($this->custom_domain) . self::portSuffix() . '/';
    }

    public function getSubdomainInHostsAttribute(): bool
    {
        if (config('app.deployin_site_path_mode')) {
            return true;
        }

        $baseDomain = config('app.deployin_base_domain', 'localhost');
        return app(HostSyncService::class)->isDomainInHosts("{$this->subdomain}.{$baseDomain}");
    }

    public function getCustomDomainInHostsAttribute(): bool
    {
        if (empty($this->custom_domain)) {
            return false;
        }

        if (config('app.deployin_site_path_mode')) {
            return true;
        }

        return app(HostSyncService::class)->isDomainInHosts($this->custom_domain);
    }

    public function getLiveUrlAttribute(): string
    {
        if (!empty($this->custom_domain) && $this->custom_domain_in_hosts) {
            return $this->custom_domain_url;
        }

        if ($this->subdomain_in_hosts) {
            return $this->subdomain_url;
        }

        return 'http://' . $this->subdomain . '.localhost' . self::portSuffix() . '/';
    }
}
