<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\GitHubController;
use App\Http\Controllers\ProjectController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public Auth Routes
|--------------------------------------------------------------------------
*/
Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);

    // Protected Auth Routes
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });
});

/*
|--------------------------------------------------------------------------
| Protected User Project Routes
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->prefix('projects')->group(function () {
    Route::get('/', [ProjectController::class, 'index']);
    Route::post('/', [ProjectController::class, 'store']);
    Route::get('/{id}', [ProjectController::class, 'show']);
    Route::post('/{id}/deploy', [ProjectController::class, 'deploy']);
    Route::post('/{id}/sync-github', [ProjectController::class, 'syncGithub']);
    Route::post('/{id}/rollback/{deployment_id}', [ProjectController::class, 'rollback']);
    Route::put('/{id}/custom-domain', [ProjectController::class, 'customDomain']);
    Route::delete('/{id}', [ProjectController::class, 'destroy']);
});

/*
|--------------------------------------------------------------------------
| GitHub Integration Routes
|--------------------------------------------------------------------------
*/
Route::get('/github/oauth/callback', [GitHubController::class, 'oauthCallback']);

Route::middleware('auth:sanctum')->prefix('github')->group(function () {
    Route::get('/status', [GitHubController::class, 'status']);
    Route::post('/connect-token', [GitHubController::class, 'connectToken']);
    Route::delete('/disconnect', [GitHubController::class, 'disconnect']);
    Route::get('/repos', [GitHubController::class, 'repos']);
    Route::get('/branches', [GitHubController::class, 'branches']);
    Route::get('/oauth/redirect', [GitHubController::class, 'oauthRedirect']);
});

/*
|--------------------------------------------------------------------------
| Admin Moderation Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'isAdmin'])->prefix('admin')->group(function () {
    Route::get('/users', [AdminController::class, 'users']);
    Route::put('/users/{id}/role', [AdminController::class, 'updateUserRole']);
    Route::get('/projects', [AdminController::class, 'projects']);
    Route::put('/projects/{id}/status', [AdminController::class, 'updateProjectStatus']);
});
