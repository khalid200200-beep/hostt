<?php

declare(strict_types=1);

use App\Http\Controllers\Web\WebAuthController;
use App\Http\Controllers\Web\WebPortalController;
use Illuminate\Support\Facades\Route;

// Public Marketing, Contract Docs & Preference Toggle
Route::get('/', [WebPortalController::class, 'landing'])->name('landing');
Route::get('/docs/openapi', [WebPortalController::class, 'docs'])->name('docs.openapi');
Route::get('/terms', [WebPortalController::class, 'terms'])->name('terms');
Route::get('/privacy', [WebPortalController::class, 'privacy'])->name('privacy');
Route::get('/contracts/openapi.yaml', [WebPortalController::class, 'rawOpenApi']);
Route::get('/contracts/manifest.schema.json', [WebPortalController::class, 'rawManifestSchema']);
Route::patch('/preferences', [WebAuthController::class, 'updatePreferences'])->name('preferences.update');

// Guest Auth Routes
Route::middleware('guest')->group(function (): void {
    Route::get('/login', [WebAuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [WebAuthController::class, 'login']);
    Route::get('/register', [WebAuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [WebAuthController::class, 'register']);
    Route::get('/forgot-password', [WebAuthController::class, 'showForgotPassword'])->name('password.request');
    Route::post('/forgot-password', [WebAuthController::class, 'sendResetLink'])->name('password.email');
});

// Authenticated Customer & Admin Portal Routes
Route::middleware('auth')->group(function (): void {
    Route::post('/logout', [WebAuthController::class, 'logout'])->name('logout');
    Route::post('/email/verify-sandbox', [WebAuthController::class, 'verifyEmailSandbox'])->name('verification.sandbox');

    Route::get('/dashboard', [WebPortalController::class, 'dashboard'])->name('dashboard');
    Route::get('/projects/create', [WebPortalController::class, 'createProject'])->name('projects.create');
    Route::get('/projects/{project}', [WebPortalController::class, 'showProject'])->name('projects.show');

    Route::get('/admin', [WebPortalController::class, 'adminConsole'])
        ->middleware('dp.admin')
        ->name('admin.console');
});
