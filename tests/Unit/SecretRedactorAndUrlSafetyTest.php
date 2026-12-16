<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Security\SecretRedactor;
use App\Domain\Security\UrlSafetyValidator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SecretRedactorAndUrlSafetyTest extends TestCase
{
    public function test_secret_redactor_scrubs_tokens_keys_urls_and_explicit_secrets(): void
    {
        $redactor = new SecretRedactor();
        $raw = "Connecting postgres://appuser:MySuperDBPass99@10.0.0.5:5432/db with API_KEY=xyz987secret and dp_agt_AbCdEfGhIjKlMnOp123456 and custom_val=UltraSecretRuntimeVal";

        $scrubbed = $redactor->redactText($raw, ['UltraSecretRuntimeVal']);

        $this->assertStringNotContainsString('MySuperDBPass99', $scrubbed);
        $this->assertStringNotContainsString('xyz987secret', $scrubbed);
        $this->assertStringNotContainsString('dp_agt_AbCdEfGhIjKlMnOp123456', $scrubbed);
        $this->assertStringNotContainsString('UltraSecretRuntimeVal', $scrubbed);
        $this->assertStringContainsString('[REDACTED_PASSWORD]', $scrubbed);
        $this->assertStringContainsString('[REDACTED_DP_TOKEN]', $scrubbed);
        $this->assertStringContainsString('[REDACTED_SECRET]', $scrubbed);
    }

    public function test_url_safety_validator_blocks_ssrf_internal_hosts_and_reserved_ports(): void
    {
        $validator = new UrlSafetyValidator();

        $this->assertSame('app.customer-example.org', $validator->assertSafeCustomDomain('APP.Customer-Example.org'));
        $this->assertSame('/api/health', $validator->assertSafeHealthPath('/api/health'));
        $this->assertSame(3000, $validator->assertSafeApplicationPort(3000));

        foreach (['127.0.0.1', '169.254.169.254', 'localhost', 'db.internal', 'service.local'] as $badHost) {
            try {
                $validator->assertSafeCustomDomain($badHost);
                $this->fail("Expected {$badHost} to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['http://169.254.169.254/latest', '//evil.example.com', '/../etc/passwd'] as $badPath) {
            try {
                $validator->assertSafeHealthPath($badPath);
                $this->fail("Expected {$badPath} to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach ([22, 80, 443, 5432, 6379, 18080] as $reservedPort) {
            try {
                $validator->assertSafeApplicationPort($reservedPort);
                $this->fail("Expected port {$reservedPort} to be rejected.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
