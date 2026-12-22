<?php

declare(strict_types=1);

namespace App\Domain\Domains;

interface AcmeCertificateServiceInterface
{
    /**
     * Request TLS certificate issuance for a verified hostname.
     *
     * @return array{status: string, mode: string, issued_at: string|null, detail: string}
     */
    public function issueCertificate(string $hostname): array;
}
