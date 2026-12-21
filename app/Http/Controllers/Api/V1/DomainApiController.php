<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Domains\ConfigurableDnsTxtResolver;
use App\Domain\Domains\DomainVerificationService;
use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\Domain;
use App\Models\Project;
use App\Policies\ProjectAccessGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DomainApiController extends Controller
{
    public function __construct(
        private readonly ProjectAccessGuard $guard,
        private readonly DomainVerificationService $domainService,
        private readonly AuditLogger $auditLogger,
    ) {}

    public function index(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin', 'developer', 'viewer'], 'project:read');

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => [
                'dns_mode' => config('deploypilot.dns.mode', 'sandbox'),
                'domains' => $project->domains()->orderBy('created_at')->get(),
            ],
        ]);
    }

    public function store(Request $request, Project $project, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $project, ['owner', 'admin'], null);

        $validated = $request->validate([
            'hostname' => ['required', 'string', 'max:253'],
        ]);

        $domain = $this->domainService->registerCustomDomain($project, $validated['hostname'], $ctx);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $domain,
        ], 201);
    }

    public function verify(Request $request, Domain $domain, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $domain->project, ['owner', 'admin'], null);

        // In local sandbox mode ONLY, allow developer to simulate publishing the TXT record in sandbox DNS cache when explicitly requested
        if (config('deploypilot.dns.mode') === 'sandbox' && $request->boolean('simulate_sandbox_txt')) {
            ConfigurableDnsTxtResolver::seedSandboxTxtRecord($domain->txt_record_name, $domain->verification_token);
        }

        $verified = $this->domainService->verifyDomainOwnership($domain, $ctx);

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => $verified,
        ]);
    }

    public function destroy(Request $request, Domain $domain, AuthContext $ctx): JsonResponse
    {
        $this->guard->assertProjectAccess($ctx, $domain->project, ['owner', 'admin'], null);

        if ($domain->type === 'platform_subdomain') {
            throw new ApiProblemException(422, 'CANNOT_DELETE_PLATFORM_SUBDOMAIN', 'Default platform subdomain cannot be removed.');
        }

        $hostname = $domain->hostname;
        $project = $domain->project;
        $domain->delete();
        $this->domainService->syncProjectGatewayConfig($project);

        $this->auditLogger->record(
            action: 'domain.removed',
            targetType: 'domain',
            targetId: $domain->id,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId(),
            metadata: ['hostname' => $hostname]
        );

        return response()->json([
            'request_id' => $request->attributes->get('request_id'),
            'data' => ['deleted' => true, 'hostname' => $hostname],
        ]);
    }
}
