<?php

declare(strict_types=1);

namespace App\Domain\Domains;

use Illuminate\Support\Facades\Cache;

class ConfigurableDnsTxtResolver implements DnsTxtResolverInterface
{
    public static function seedSandboxTxtRecord(string $recordName, string $txtValue): void
    {
        $key = 'dp_sandbox_dns_txt:'.strtolower($recordName);
        $existing = (array) Cache::get($key, []);
        $existing[] = $txtValue;
        Cache::put($key, array_values(array_unique($existing)), now()->addHours(2));
    }

    public function resolveTxtRecords(string $recordName): array
    {
        $platformCfg = \App\Models\PlatformSetting::getValue('platform_config', []);
        $mode = (string) ($platformCfg['dns_mode'] ?? config('deploypilot.dns.mode', 'sandbox'));
        $normalized = strtolower(rtrim($recordName, '.'));

        if ($mode === 'sandbox') {
            return (array) Cache::get('dp_sandbox_dns_txt:'.$normalized, []);
        }

        $records = @dns_get_record($normalized, DNS_TXT);
        if (! is_array($records)) {
            return [];
        }

        $values = [];
        foreach ($records as $rec) {
            if (isset($rec['txt']) && is_string($rec['txt'])) {
                $values[] = $rec['txt'];
            }
        }

        return $values;
    }
}
