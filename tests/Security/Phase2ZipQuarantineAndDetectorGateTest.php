<?php

declare(strict_types=1);

namespace Tests\Security;

use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Fixtures\FixtureArchiveBuilder;
use Tests\TestCase;

class Phase2ZipQuarantineAndDetectorGateTest extends TestCase
{
    use RefreshDatabase;

    private string $customerToken;

    private string $projectId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(PlanSeeder::class);

        $reg = $this->postJson('/api/v1/auth/register', [
            'name' => 'Phase2 Tester',
            'email' => 'phase2@test.invalid',
            'password' => 'StrongPass#2026!',
            'plan_code' => 'business',
        ])->assertCreated();

        $this->customerToken = $reg->json('data.access_token');

        $proj = $this->withToken($this->customerToken)->postJson('/api/v1/projects', [
            'name' => 'Detector Test Project',
            'deploy_method' => 'zip',
        ])->assertCreated();

        $this->projectId = $proj->json('data.id');
    }

    public function test_malicious_archives_are_rejected_in_quarantine_without_extraction(): void
    {
        // 1. Zip Slip Path Traversal
        $zipSlip = FixtureArchiveBuilder::createZipFromMap([
            'index.html' => '<h1>Hello</h1>',
            '../../etc/passwd' => 'root:x:0:0::/root:/bin/sh',
        ]);
        $this->uploadAndExpectRejection($zipSlip, 'ZIP_PATH_TRAVERSAL_DETECTED');
        @unlink($zipSlip);

        // 2. Absolute Path
        $absZip = FixtureArchiveBuilder::createZipFromMap([
            '/etc/shadow' => 'forged',
        ]);
        $this->uploadAndExpectRejection($absZip, 'ZIP_ABSOLUTE_PATH_FORBIDDEN');
        @unlink($absZip);

        // 3. Symbolic Link (Unix mode 0120777)
        $symlinkZip = FixtureArchiveBuilder::createZipFromMap(
            ['public/secret_link' => '/etc/passwd'],
            ['public/secret_link' => 0120777]
        );
        $this->uploadAndExpectRejection($symlinkZip, 'ZIP_SYMLINK_FORBIDDEN');
        @unlink($symlinkZip);

        // 4. Special Block Device (Unix mode 0060660)
        $deviceZip = FixtureArchiveBuilder::createZipFromMap(
            ['dev/sda1' => ''],
            ['dev/sda1' => 0060660]
        );
        $this->uploadAndExpectRejection($deviceZip, 'ZIP_SPECIAL_DEVICE_FORBIDDEN');
        @unlink($deviceZip);

        // 5. High-Ratio Zip Bomb (> 100:1 compression ratio on > 64 KiB file)
        $bombZip = FixtureArchiveBuilder::createZipFromMap([
            'index.html' => str_repeat('0', 400000),
        ]);
        $this->uploadAndExpectRejection($bombZip, 'ZIP_BOMB_RATIO_EXCEEDED');
        @unlink($bombZip);

        // 6. Nested Archive (.tar.gz inside ZIP)
        $nestedZip = FixtureArchiveBuilder::createZipFromMap([
            'index.html' => '<h1>Hi</h1>',
            'payload/layer2.tar.gz' => 'fake-tar-gz-bytes',
        ]);
        $this->uploadAndExpectRejection($nestedZip, 'ZIP_NESTED_ARCHIVE_FORBIDDEN');
        @unlink($nestedZip);

        // 7. Forbidden .env secret file
        $dotenvZip = FixtureArchiveBuilder::createZipFromMap([
            'index.html' => '<h1>Hi</h1>',
            '.env' => 'APP_KEY=base64:leaked',
        ]);
        $this->uploadAndExpectRejection($dotenvZip, 'ZIP_DOTENV_SECRET_FILE_FORBIDDEN');
        @unlink($dotenvZip);

        // 8. Embedded PEM Private Key inside source
        $pemKeyZip = FixtureArchiveBuilder::createZipFromMap([
            'config/key.pem' => "-----BEGIN RSA PRIVATE KEY-----\nMIIEpAIBAAKCAQEA...\n-----END RSA PRIVATE KEY-----",
        ]);
        $this->uploadAndExpectRejection($pemKeyZip, 'ZIP_EMBEDDED_SECRET_DETECTED');
        @unlink($pemKeyZip);
    }

    public function test_manifest_schema_blocks_command_injection_and_privilege_escalation(): void
    {
        $badManifestZip = FixtureArchiveBuilder::createZipFromMap([
            'index.html' => '<h1>App</h1>',
            'deploypilot.json' => json_encode([
                'schema_version' => 1,
                'framework' => 'html-static',
                'runtime' => 'nginx-static-1.27',
                'port' => 8080,
                'health_path' => '/',
                'build_profile' => 'static-copy',
                'start_profile' => 'nginx-unprivileged',
                'privileged' => true,
                'host_command' => 'cat /etc/shadow',
            ], JSON_THROW_ON_ERROR),
        ]);

        $artifactId = $this->uploadValidZipAndGetArtifactId($badManifestZip);
        @unlink($badManifestZip);

        $this->withToken($this->customerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/analyses", [
                'artifact_id' => $artifactId,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ANALYSIS_DETECTION_FAILED');
    }

    public function test_all_five_mvp_framework_fixtures_are_detected_deterministically_without_code_execution(): void
    {
        $expectedMatrix = [
            'html-static' => ['framework' => 'html-static', 'status' => 'ready', 'migrations' => false],
            'react-vite' => ['framework' => 'react-vite', 'status' => 'ready', 'migrations' => false],
            'node-express' => ['framework' => 'node-express', 'status' => 'needs_configuration', 'migrations' => false],
            'nextjs' => ['framework' => 'nextjs', 'status' => 'ready', 'migrations' => false],
            'laravel-mysql' => ['framework' => 'laravel-mysql', 'status' => 'needs_configuration', 'migrations' => true],
        ];

        foreach ($expectedMatrix as $fixtureDir => $expected) {
            $zipPath = FixtureArchiveBuilder::buildValidFixtureZip($fixtureDir);
            $artifactId = $this->uploadValidZipAndGetArtifactId($zipPath);
            @unlink($zipPath);

            $resp = $this->withToken($this->customerToken)
                ->postJson("/api/v1/projects/{$this->projectId}/analyses", [
                    'artifact_id' => $artifactId,
                ])
                ->assertStatus(202);

            $this->assertSame($expected['framework'], $resp->json('data.detected_framework'), "Failed framework detection for {$fixtureDir}");
            $this->assertSame($expected['status'], $resp->json('data.status'), "Failed readiness status for {$fixtureDir}");
            $this->assertSame($expected['migrations'], $resp->json('data.build_plan.requires_migration_approval'), "Failed migration detection for {$fixtureDir}");
        }
    }

    private function uploadAndExpectRejection(string $zipFilePath, string $expectedErrorCode): void
    {
        $raw = (string) file_get_contents($zipFilePath);
        $auth = $this->withToken($this->customerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/uploads", [
                'size_bytes' => strlen($raw),
            ])
            ->assertCreated();

        $uploadId = $auth->json('data.upload_id');
        $uploadUrl = $auth->json('data.upload_url');
        $relativeUrl = parse_url($uploadUrl, PHP_URL_PATH).'?'.parse_url($uploadUrl, PHP_URL_QUERY);

        $this->call('PUT', $relativeUrl, [], [], [], ['CONTENT_TYPE' => 'application/zip'], $raw)
            ->assertOk();

        $this->withToken($this->customerToken)
            ->postJson("/api/v1/uploads/{$uploadId}/complete")
            ->assertStatus(422)
            ->assertJsonPath('error.code', $expectedErrorCode);
    }

    private function uploadValidZipAndGetArtifactId(string $zipFilePath): string
    {
        $raw = (string) file_get_contents($zipFilePath);
        $sha = hash('sha256', $raw);

        $auth = $this->withToken($this->customerToken)
            ->postJson("/api/v1/projects/{$this->projectId}/uploads", [
                'size_bytes' => strlen($raw),
                'sha256' => $sha,
            ])
            ->assertCreated();

        $uploadId = $auth->json('data.upload_id');
        $uploadUrl = $auth->json('data.upload_url');
        $relativeUrl = parse_url($uploadUrl, PHP_URL_PATH).'?'.parse_url($uploadUrl, PHP_URL_QUERY);

        $this->call('PUT', $relativeUrl, [], [], [], ['CONTENT_TYPE' => 'application/zip'], $raw)
            ->assertOk();

        $complete = $this->withToken($this->customerToken)
            ->postJson("/api/v1/uploads/{$uploadId}/complete", ['sha256' => $sha])
            ->assertOk();

        return (string) $complete->json('data.artifact.id');
    }
}
