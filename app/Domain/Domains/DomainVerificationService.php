<?php

declare(strict_types=1);

namespace App\Domain\Domains;

use App\Domain\Identity\AuthContext;
use App\Domain\Security\ApiProblemException;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\UrlSafetyValidator;
use App\Models\Domain;
use App\Models\Project;
use Illuminate\Support\Str;
use InvalidArgumentException;

class DomainVerificationService
{
    public function __construct(
        private readonly UrlSafetyValidator $urlSafetyValidator,
        private readonly DnsTxtResolverInterface $dnsResolver,
        private readonly AuditLogger $auditLogger,
        private readonly AcmeCertificateServiceInterface $acmeService,
    ) {}

    public function registerCustomDomain(Project $project, string $rawHostname, AuthContext $ctx): Domain
    {
        $tenant = $project->tenant()->with('activeSubscription.plan')->first();
        $plan = $tenant?->activeSubscription?->plan;

        if ($plan && ! $plan->allows_custom_domains) {
            throw new ApiProblemException(
                422,
                'PLAN_CUSTOM_DOMAINS_NOT_INCLUDED',
                "Plan '{$plan->code}' does not include external custom domains."
            );
        }

        try {
            $hostname = $this->urlSafetyValidator->assertSafeCustomDomain($rawHostname);
        } catch (InvalidArgumentException $e) {
            throw new ApiProblemException(422, 'UNSAFE_OR_INVALID_DOMAIN', $e->getMessage());
        }

        if (Domain::query()->where('hostname', $hostname)->exists()) {
            throw new ApiProblemException(409, 'DOMAIN_ALREADY_REGISTERED', "Domain '{$hostname}' is already registered.");
        }

        $prefix = (string) config('deploypilot.dns.txt_prefix', '_deploypilot-challenge');
        $token = 'dp-verify='.Str::random(32);

        $domain = Domain::query()->create([
            'tenant_id' => $project->tenant_id,
            'project_id' => $project->id,
            'hostname' => $hostname,
            'type' => 'custom_domain',
            'verification_token' => $token,
            'txt_record_name' => "{$prefix}.{$hostname}",
            'verification_status' => 'pending',
            'ssl_status' => 'pending',
        ]);

        $this->auditLogger->record(
            action: 'domain.registered',
            targetType: 'domain',
            targetId: $domain->id,
            tenantId: $project->tenant_id,
            projectId: $project->id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId(),
            metadata: ['hostname' => $hostname, 'txt_record_name' => $domain->txt_record_name]
        );

        return $domain;
    }

    public function verifyDomainOwnership(Domain $domain, AuthContext $ctx): Domain
    {
        if ($domain->type === 'platform_subdomain' || $domain->verification_status === 'verified') {
            return $domain;
        }

        $txtValues = $this->dnsResolver->resolveTxtRecords($domain->txt_record_name);
        $matched = in_array($domain->verification_token, $txtValues, true);

        if (! $matched) {
            $domain->update([
                'verification_status' => 'failed',
                'ssl_status' => 'pending',
            ]);

            throw new ApiProblemException(
                422,
                'DOMAIN_TXT_VERIFICATION_FAILED',
                "Expected TXT value not found at {$domain->txt_record_name}.",
                [
                    'txt_record_name' => $domain->txt_record_name,
                    'expected_value' => $domain->verification_token,
                    'dns_mode' => config('deploypilot.dns.mode', 'sandbox'),
                ]
            );
        }

        $acmeResult = $this->acmeService->issueCertificate($domain->hostname);

        $domain->update([
            'verification_status' => 'verified',
            'ssl_status' => $acmeResult['status'],
            'verified_at' => now(),
            'ssl_issued_at' => $acmeResult['status'] === 'active' ? now() : null,
        ]);

        $this->auditLogger->record(
            action: 'domain.verified',
            targetType: 'domain',
            targetId: $domain->id,
            tenantId: $domain->tenant_id,
            projectId: $domain->project_id,
            actorType: $ctx->actorType(),
            actorId: $ctx->actorId(),
            metadata: [
                'hostname' => $domain->hostname,
                'ssl_status' => $acmeResult['status'],
                'acme_mode' => $acmeResult['mode'],
                'acme_detail' => $acmeResult['detail'],
            ]
        );

        return $domain->fresh();
    }
}
