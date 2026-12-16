<?php

declare(strict_types=1);

namespace App\Domain\Domains;

use Illuminate\Support\Facades\Cache;

interface DnsTxtResolverInterface
{
    /**
     * Resolve TXT record values for a fully qualified record name.
     *
     * @return array<int, string>
     */
    public function resolveTxtRecords(string $recordName): array;
}
