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
    // Public auth, market-test plans, agent pairing request & one-time exchange, and HMAC-signed billing webhooks
    Route::get('/plans', [BillingApiController::class, 'plans']);
    Route::post('/auth/register', [AuthApiController::class, 'register']);
    Route::post('/auth/token', [AuthApiController::class, 'issueToken']);
    Route::post('/agent-sessions/request', [AgentSessionApiController::class, 'requestPairing'])
        ->middleware('throttle:agent-exchange');
    Route::post('/agent-sessions/exchange', [AgentSessionApiController::class, 'exchange'])
        ->middleware('throttle:agent-exchange');
    Route::post('/billing/webhooks/{provider}', [BillingApiController::class, 'webhook']);

    // Signed Presigned-style Upload PUT/POST & Resumable Chunk PATCH/POST Targets (HMAC signature authenticated)
    Route::match(['PUT', 'POST'], '/uploads/{upload}/content', [UploadAndAnalysisApiController::class, 'uploadSignedContent']);
    Route::match(['PATCH', 'POST'], '/uploads/{upload}/chunks', [UploadAndAnalysisApiController::class, 'uploadSignedChunk']);

    // Authenticated Tenant & Agent Endpoints
    Route::middleware(['dp.auth'])->group(function (): void {
        Route::get('/auth/me', [AuthApiController::class, 'me']);

        // Projects, Lifecycle Controls, Multi-Service, Storage, Metrics & Security
        Route::get('/projects', [ProjectApiController::class, 'index']);
        Route::post('/projects', [ProjectApiController::class, 'store']);
        Route::get('/projects/{project}', [ProjectApiController::class, 'show']);
        Route::patch('/projects/{project}', [ProjectApiController::class, 'update']);
        Route::delete('/projects/{project}', [ProjectApiController::class, 'destroy']);
        Route::post('/projects/{project}/restart', [ProjectApiController::class, 'restart'])
            ->middleware('throttle:project-restart');
        Route::post('/projects/{project}/stop', [ProjectApiController::class, 'stop']);
        Route::post('/projects/{project}/start', [ProjectApiController::class, 'start']);

        Route::get('/projects/{project}/services', [ProjectApiController::class, 'services']);
        Route::get('/projects/{project}/volumes', [ProjectApiController::class, 'volumes']);
        Route::post('/projects/{project}/volumes', [ProjectApiController::class, 'storeVolume']);
        Route::get('/projects/{project}/metrics', [ProjectApiController::class, 'metrics']);
        Route::get('/projects/{project}/security', [ProjectApiController::class, 'security']);

        // Uploads (Direct & Resumable) & Deterministic Analysis
        Route::post('/projects/{project}/uploads', [UploadAndAnalysisApiController::class, 'authorizeUpload']);
        Route::get('/uploads/{upload}', [UploadAndAnalysisApiController::class, 'showUpload']);
        Route::post('/uploads/{upload}/complete', [UploadAndAnalysisApiController::class, 'completeUpload']);
        Route::post('/projects/{project}/analyses', [UploadAndAnalysisApiController::class, 'startAnalysis']);
        Route::get('/analyses/{analysis}', [UploadAndAnalysisApiController::class, 'showAnalysis']);

        // Agent Pairing, Approval & Session Revocation
        Route::get('/projects/{project}/agent-sessions', [AgentSessionApiController::class, 'index']);
        Route::post('/projects/{project}/agent-sessions', [AgentSessionApiController::class, 'store']);
        Route::post('/agent-sessions/{session}/approve', [AgentSessionApiController::class, 'approve']);
        Route::delete('/agent-sessions/{session}', [AgentSessionApiController::class, 'destroy']);

        // Unified Deployments, Redacted Logs, AI Deployment Doctor, Rollback & Encrypted Environment Secrets
        Route::get('/projects/{project}/deployments', [DeploymentApiController::class, 'index']);
        Route::post('/projects/{project}/deployments', [DeploymentApiController::class, 'store']);
        Route::get('/deployments/{deployment}', [DeploymentApiController::class, 'show']);
        Route::get('/deployments/{deployment}/logs', [DeploymentApiController::class, 'logs']);
        Route::post('/deployments/{deployment}/cancel', [DeploymentApiController::class, 'cancel']);
        Route::post('/deployments/{deployment}/diagnose', [DeploymentApiController::class, 'diagnose']);
        Route::get('/projects/{project}/releases', [DeploymentApiController::class, 'releases']);
        Route::post('/projects/{project}/rollback', [DeploymentApiController::class, 'rollback']);

        Route::get('/projects/{project}/environment', [EnvironmentApiController::class, 'index']);
        Route::put('/projects/{project}/environment/{key}', [EnvironmentApiController::class, 'upsert']);
        Route::delete('/projects/{project}/environment/{key}', [EnvironmentApiController::class, 'destroy']);

        // Commercial Sandbox Billing, Managed Data Services (PostgreSQL/MySQL/MongoDB/Redis), Custom Domains, Encrypted Backups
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
            Route::put('/ai-settings', [AdminApiController::class, 'updateAiSettings']);
            Route::put('/security-settings', [AdminApiController::class, 'updateSecuritySettings']);
            Route::put('/billing-settings', [AdminApiController::class, 'updateBillingSettings']);
            Route::put('/mail-settings', [AdminApiController::class, 'updateMailSettings']);
            Route::put('/platform-settings', [AdminApiController::class, 'updatePlatformSettings']);
            Route::post('/servers', [AdminApiController::class, 'registerServer']);
            Route::post('/servers/{server}/prune-cache', [AdminApiController::class, 'pruneBuildCache']);
            Route::post('/users', [AdminApiController::class, 'createUser']);
            Route::put('/users/{user}', [AdminApiController::class, 'updateUser']);
            Route::post('/tenants/{tenant}/suspension', [AdminApiController::class, 'toggleTenantSuspension']);
            Route::post('/projects/{project}/stop-deployments', [AdminApiController::class, 'stopProjectDeployments']);
            Route::put('/servers/{server}/thresholds', [AdminApiController::class, 'updateServerThresholds']);
            Route::put('/plans/{plan}', [AdminApiController::class, 'updatePlan']);
        });
    });
});
