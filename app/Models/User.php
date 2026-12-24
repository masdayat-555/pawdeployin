<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'github_username',
        'github_avatar',
        'github_token',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'github_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'github_token' => 'encrypted',
        ];
    }

    /**
     * Get the projects for the user.
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * Check if user is admin.
     */
    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /**
     * Check if user is pro.
     */
    public function isPro(): bool
    {
        return $this->role === 'pro' || $this->role === 'admin';
    }

    /**
     * Get quota details.
     */
    public function getQuota(): array
    {
        $role = $this->role ?? 'free';
        $maxProjects = match ($role) {
            'free' => 3,
            'pro' => 20,
            'admin' => 999999,
            default => 3,
        };

        $maxFileSizeMb = match ($role) {
            'free' => 10,
            'pro' => 100,
            'admin' => 100,
            default => 10,
        };

        $canCustomDomain = $role === 'pro' || $role === 'admin';

        return [
            'used_projects' => $this->projects()->count(),
            'max_projects' => $maxProjects,
            'max_file_size_mb' => $maxFileSizeMb,
            'can_custom_domain' => $canCustomDomain,
        ];
    }
}
