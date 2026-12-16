<?php

declare(strict_types=1);

namespace App\Domain\Security;

class ZipValidationReport
{
    /**
     * @param  array<int, string>  $entries
     * @param  array<string, string>  $metadataFiles
     * @param  array<int, string>  $warnings
     */
    public function __construct(
        public readonly bool $valid,
        public readonly int $compressedBytes,
        public readonly int $uncompressedBytes,
        public readonly int $fileCount,
        public readonly string $sha256Digest,
        public readonly array $entries = [],
        public readonly array $metadataFiles = [],
        public readonly array $warnings = [],
        public readonly ?string $rejectionCode = null,
        public readonly ?string $rejectionReason = null,
    ) {}
}
