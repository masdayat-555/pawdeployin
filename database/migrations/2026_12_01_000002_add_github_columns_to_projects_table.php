<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('github_repo')->nullable()->after('custom_domain');
            $table->string('github_branch')->nullable()->after('github_repo');
            $table->string('github_root_dir')->nullable()->after('github_branch');
        });
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropColumn(['github_repo', 'github_branch', 'github_root_dir']);
        });
    }
};
