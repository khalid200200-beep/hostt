<?php

declare(strict_types=1);

namespace App\Domain\Security;

use InvalidArgumentException;

class UrlSafetyValidator
{
    private const RESERVED_INTERNAL_PORTS = [
        22, 25, 80, 443, 2375, 2376, 3306, 5432, 6379, 9000, 9001, 18080, 54329, 63799,
    ];

    /**
     * Validate a custom domain hostname preventing SSRF, internal host targeting, and IP literals.
     */
    public function assertSafeCustomDomain(string $hostname): string
    {
        $normalized = strtolower(trim($hostname));

        if ($normalized === '' || strlen($normalized) > 253) {
            throw new InvalidArgumentException('Invalid domain length.');
        }

        // Reject IPv4 or IPv6 literals directly
        if (filter_var($normalized, FILTER_VALIDATE_IP) !== false || str_contains($normalized, ':')) {
            throw new InvalidArgumentException('IP literals and ports are not allowed as custom domains.');
        }

        // Block internal/reserved suffixes
        $forbiddenSuffixes = ['.localhost', '.local', '.internal', '.lan', '.corp', '.home', '.arpa'];
        if ($normalized === 'localhost') {
            throw new InvalidArgumentException('Localhost is not allowed.');
        }
        foreach ($forbiddenSuffixes as $suffix) {
            if (str_ends_with($normalized, $suffix)) {
                throw new InvalidArgumentException("Reserved internal domain suffix ({$suffix}) is forbidden.");
            }
        }

        $configuredDomain = (function_exists('app') && app()->bound('config'))
            ? (string) config('deploypilot.apps_base_domain', 'apps.deploypilot.local')
            : 'apps.deploypilot.local';
        $appsDomain = strtolower($configuredDomain);
        if ($normalized === $appsDomain || str_ends_with($normalized, '.'.$appsDomain)) {
            throw new InvalidArgumentException('Platform subdomain namespace cannot be registered as an external custom domain.');
        }

        // Must match strict RFC 1123 multi-label public domain
        if (! preg_match('/^(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $normalized)) {
            throw new InvalidArgumentException('Hostname does not match valid public domain syntax.');
        }

        return $normalized;
    }

    /**
     * Validate a relative container health check path preventing SSRF or open redirect tricks.
     */
    public function assertSafeHealthPath(string $path): string
    {
        $trimmed = trim($path);

        if ($trimmed === '' || ! str_starts_with($trimmed, '/')) {
            throw new InvalidArgumentException('Health check path must start with "/".');
        }

        if (str_starts_with($trimmed, '//') || str_contains($trimmed, '://') || str_contains($trimmed, '@') || str_contains($trimmed, '..')) {
            throw new InvalidArgumentException('Health check path must be a safe relative path without schemes or traversal.');
        }

        if (! preg_match('/^\/[A-Za-z0-9\-._~\/]*$/', $trimmed)) {
            throw new InvalidArgumentException('Health check path contains disallowed characters.');
        }

        return $trimmed;
    }

    /**
     * Validate an application listening port inside an isolated container.
     */
    public function assertSafeApplicationPort(int $port): int
    {
        if ($port < 1024 || $port > 65535) {
            throw new InvalidArgumentException('Application port must be unprivileged (1024-65535).');
        }

        if (in_array($port, self::RESERVED_INTERNAL_PORTS, true)) {
            throw new InvalidArgumentException("Port {$port} is reserved for platform infrastructure.");
        }

        return $port;
    }

    /**
     * Check whether an IPv4/IPv6 address belongs to private, loopback, link-local, or cloud metadata space.
     */
    public function isPublicRoutableIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }
}
