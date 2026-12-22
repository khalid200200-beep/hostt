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

        $project = $domain->project;
        if ($project) {
            $this->syncProjectGatewayConfig($project);
        }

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

    /**
     * Rewrite storage/app/gateway-configs/{project_id}.conf with the project's platform subdomain
     * and all verified custom domains so the host Nginx sync timer binds them and issues SSL automatically.
     */
    public function syncProjectGatewayConfig(Project $project): bool
    {
        $sitesDir = rtrim((string) config('deploypilot.worker.nginx_sites_dir', storage_path('app/gateway-configs')), '/');
        if (! is_dir($sitesDir)) {
            @mkdir($sitesDir, 0750, true);
        }

        $confPath = "{$sitesDir}/{$project->id}.conf";
        $upstreamPort = 0;

        $project->loadMissing(['currentRelease', 'domains']);
        if ($project->currentRelease && ! empty($project->currentRelease->upstream_port)) {
            $upstreamPort = (int) $project->currentRelease->upstream_port;
        }

        if ($upstreamPort <= 0 && is_file($confPath)) {
            $existing = (string) @file_get_contents($confPath);
            if (preg_match('/proxy_pass\s+http:\/\/127\.0\.0\.1:(\d+)/', $existing, $m)) {
                $upstreamPort = (int) $m[1];
            }
        }

        if ($upstreamPort <= 0) {
            return false;
        }

        $hostnames = [];
        if ($project->subdomain) {
            $hostnames[] = strtolower(trim($project->subdomain));
        }

        foreach ($project->domains as $d) {
            if ($d->type === 'platform_subdomain' || $d->verification_status === 'verified') {
                $host = strtolower(trim((string) $d->hostname));
                if ($host !== '' && preg_match('/^[a-z0-9][a-z0-9.-]{1,251}[a-z0-9]$/', $host)) {
                    $hostnames[] = $host;
                }
            }
        }

        $hostnames = array_values(array_unique($hostnames));
        if ($hostnames === []) {
            return false;
        }

        $serverNames = implode(' ', $hostnames);
        $content = <<<NGINX
# Managed by DeployPilot Restricted Gateway Worker — DO NOT EDIT WITH AI
# Project: {$project->id} | Synced: {$serverNames}
server {
    listen 80;
    server_name {$serverNames};

    location / {
        proxy_pass http://127.0.0.1:{$upstreamPort};
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_read_timeout 60s;
        client_max_body_size 50m;
    }
}
NGINX;

        $tmpPath = "{$confPath}.tmp";
        file_put_contents($tmpPath, $content."\n");
        @chmod($tmpPath, 0644);
        rename($tmpPath, $confPath);

        return true;
    }
}
