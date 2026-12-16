<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AdminApiController;
use App\Http\Controllers\Api\V1\AgentSessionApiController;
use App\Http\Controllers\Api\V1\AuthApiController;
use App\Http\Controllers\Api\V1\BackupApiController;
use App\Http\Controllers\Api\V1\BillingApiController;
use App\Http\Controllers\Api\V1\DatabaseApiController;
use App\Http\Controllers\Api\V1\DeploymentApiController;
use App\Http\Controllers\Api\V1\DomainApiController;
use App\Http\Controllers\Api\V1\EnvironmentApiController;
use App\Http\Controllers\Api\V1\ProjectApiController;
use App\Http\Controllers\Api\V1\UploadAndAnalysisApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['throttle:api-v1'])->group(function (): void {
    // Public auth, market-test plans, one-time pairing exchange, and HMAC-signed billing webhooks
    Route::get('/plans', [BillingApiController::class, 'plans']);
    Route::post('/auth/register', [AuthApiController::class, 'register']);
    Route::post('/auth/token', [AuthApiController::class, 'issueToken']);
    Route::post('/agent-sessions/exchange', [AgentSessionApiController::class, 'exchange'])
        ->middleware('throttle:agent-exchange');
    Route::post('/billing/webhooks/{provider}', [BillingApiController::class, 'webhook']);

    // Signed Presigned-style Upload PUT/POST Target (HMAC signature authenticated)
    Route::match(['PUT', 'POST'], '/uploads/{upload}/content', [UploadAndAnalysisApiController::class, 'uploadSignedContent']);

    // Authenticated Tenant & Agent Endpoints
    Route::middleware(['dp.auth'])->group(function (): void {
        Route::get('/auth/me', [AuthApiController::class, 'me']);

        Route::get('/projects', [ProjectApiController::class, 'index']);
        Route::post('/projects', [ProjectApiController::class, 'store']);
        Route::get('/projects/{project}', [ProjectApiController::class, 'show']);
        Route::post('/projects/{project}/restart', [ProjectApiController::class, 'restart'])
            ->middleware('throttle:project-restart');
        Route::post('/projects/{project}/stop', [ProjectApiController::class, 'stop']);
        Route::post('/projects/{project}/start', [ProjectApiController::class, 'start']);

        // Phase 2: Uploads & Deterministic Analysis
        Route::post('/projects/{project}/uploads', [UploadAndAnalysisApiController::class, 'authorizeUpload']);
        Route::post('/uploads/{upload}/complete', [UploadAndAnalysisApiController::class, 'completeUpload']);
        Route::post('/projects/{project}/analyses', [UploadAndAnalysisApiController::class, 'startAnalysis']);
        Route::get('/analyses/{analysis}', [UploadAndAnalysisApiController::class, 'showAnalysis']);

        // Phase 3: Agent Pairing, Approval & Session Revocation
        Route::get('/projects/{project}/agent-sessions', [AgentSessionApiController::class, 'index']);
        Route::post('/projects/{project}/agent-sessions', [AgentSessionApiController::class, 'store']);
        Route::post('/agent-sessions/{session}/approve', [AgentSessionApiController::class, 'approve']);
        Route::delete('/agent-sessions/{session}', [AgentSessionApiController::class, 'destroy']);

        // Phase 4: Unified Deployments, Logs, Rollback & Encrypted Environment Secrets
        Route::get('/projects/{project}/deployments', [DeploymentApiController::class, 'index']);
        Route::post('/projects/{project}/deployments', [DeploymentApiController::class, 'store']);
        Route::get('/deployments/{deployment}', [DeploymentApiController::class, 'show']);
        Route::get('/deployments/{deployment}/logs', [DeploymentApiController::class, 'logs']);
        Route::post('/deployments/{deployment}/cancel', [DeploymentApiController::class, 'cancel']);
        Route::get('/projects/{project}/releases', [DeploymentApiController::class, 'releases']);
        Route::post('/projects/{project}/rollback', [DeploymentApiController::class, 'rollback']);

        Route::get('/projects/{project}/environment', [EnvironmentApiController::class, 'index']);
        Route::put('/projects/{project}/environment/{key}', [EnvironmentApiController::class, 'upsert']);
        Route::delete('/projects/{project}/environment/{key}', [EnvironmentApiController::class, 'destroy']);

        // Phase 5: Commercial Sandbox Billing, Managed Databases, Custom Domains, Encrypted Backups
        Route::get('/billing/status', [BillingApiController::class, 'status']);
        Route::post('/billing/checkout', [BillingApiController::class, 'checkout']);
        Route::post('/billing/invoices/{invoice}/simulate-sandbox-webhook', [BillingApiController::class, 'simulateSandboxWebhook']);

        Route::get('/projects/{project}/databases', [DatabaseApiController::class, 'index']);
        Route::post('/projects/{project}/databases', [DatabaseApiController::class, 'store']);

        Route::get('/projects/{project}/domains', [DomainApiController::class, 'index']);
        Route::post('/projects/{project}/domains', [DomainApiController::class, 'store']);
        Route::post('/domains/{domain}/verify', [DomainApiController::class, 'verify']);
        Route::delete('/domains/{domain}', [DomainApiController::class, 'destroy']);

        Route::get('/projects/{project}/backups', [BackupApiController::class, 'index']);
        Route::post('/projects/{project}/backups', [BackupApiController::class, 'store']);
        Route::post('/backups/{backup}/verify-restore', [BackupApiController::class, 'verifyRestore']);

        // Platform Administrator Console API
        Route::prefix('admin')->middleware(['dp.admin'])->group(function (): void {
            Route::get('/overview', [AdminApiController::class, 'overview']);
            Route::post('/tenants/{tenant}/suspension', [AdminApiController::class, 'toggleTenantSuspension']);
            Route::post('/projects/{project}/stop-deployments', [AdminApiController::class, 'stopProjectDeployments']);
            Route::put('/servers/{server}/thresholds', [AdminApiController::class, 'updateServerThresholds']);
            Route::put('/plans/{plan}', [AdminApiController::class, 'updatePlan']);
        });
    });
});
