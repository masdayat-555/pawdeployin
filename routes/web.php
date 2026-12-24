<?php

use App\Http\Controllers\SiteController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Direct Fallback Route: http://localhost:8000/sites/{subdomain}/{path?}
|--------------------------------------------------------------------------
*/
Route::get('/sites/{subdomain}/{path?}', [SiteController::class, 'serve'])->where('path', '.*');

/*
|--------------------------------------------------------------------------
| Host-Based Domain Routing (Subdomain & Custom Domain)
| Handles:
|   - http://{subdomain}.localhost:8000/{path?}
|   - http://{subdomain}.deployin.test:8000/{path?}
|   - http://{custom_domain}:8000/{path?}
|   - http://localhost:8000/ (Platform Health Check)
|--------------------------------------------------------------------------
*/
Route::get('/{path?}', [SiteController::class, 'handleRequest'])
    ->where('path', '^(?!api(?:/|$)|sanctum(?:/|$)|sites(?:/|$)|up(?:/|$)).*');
