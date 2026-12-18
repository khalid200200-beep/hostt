<?php

declare(strict_types=1);

namespace App\Domain\Deployments;

use App\Domain\Security\UrlSafetyValidator;
use InvalidArgumentException;
use JsonSchema\Validator;

class ManifestValidator
{
    public function __construct(
        private readonly UrlSafetyValidator $urlSafetyValidator
    ) {}

    /**
     * Parse and validate deploypilot.json strictly against contracts/manifest.schema.json (v1 & v2 multi-service).
     *
     * @return array<string, mixed>
     */
    public function validateJson(string $rawJson): array
    {
        try {
            $decodedObject = json_decode($rawJson, false, 16, JSON_THROW_ON_ERROR);
            $decodedArray = json_decode($rawJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException('deploypilot.json is not valid JSON: '.$e->getMessage());
        }

        if (! is_object($decodedObject) || ! is_array($decodedArray)) {
            throw new InvalidArgumentException('deploypilot.json root must be a JSON object.');
        }

        $schemaPath = base_path('contracts/manifest.schema.json');
        $schemaObject = json_decode((string) file_get_contents($schemaPath), false, 32, JSON_THROW_ON_ERROR);

        $validator = new Validator();
        $validator->validate($decodedObject, $schemaObject);

        if (! $validator->isValid()) {
            $first = $validator->getErrors()[0] ?? ['property' => '', 'message' => 'Schema violation'];
            $prop = $first['property'] !== '' ? "[{$first['property']}] " : '';
            throw new InvalidArgumentException('Manifest schema violation: '.$prop.$first['message']);
        }

        $this->urlSafetyValidator->assertSafeApplicationPort((int) $decodedArray['port']);
        $this->urlSafetyValidator->assertSafeHealthPath((string) $decodedArray['health_path']);

        if (isset($decodedArray['root_dir']) && str_contains((string) $decodedArray['root_dir'], '..')) {
            throw new InvalidArgumentException('Manifest root_dir must not contain path traversal.');
        }

        $this->assertFrameworkProfiles(
            (string) $decodedArray['framework'],
            (string) $decodedArray['runtime'],
            (string) $decodedArray['build_profile'],
            (string) $decodedArray['start_profile']
        );

        // Validate Multi-Service components if present
        $components = (array) ($decodedArray['components'] ?? []);
        $seenComponentNames = [];
        foreach ($components as $comp) {
            if (! is_array($comp)) {
                throw new InvalidArgumentException('Invalid component definition in manifest.');
            }
            $cName = (string) ($comp['name'] ?? '');
            if (isset($seenComponentNames[$cName])) {
                throw new InvalidArgumentException("Duplicate component name '{$cName}' in manifest.");
            }
            $seenComponentNames[$cName] = true;

            if (str_contains((string) ($comp['root_dir'] ?? '.'), '..')) {
                throw new InvalidArgumentException("Component '{$cName}' root_dir must not contain path traversal.");
            }

            $this->assertFrameworkProfiles(
                (string) $comp['framework'],
                (string) $comp['runtime'],
                (string) $comp['build_profile'],
                (string) $comp['start_profile']
            );

            $role = (string) $comp['role'];
            if (in_array($role, ['frontend', 'backend', 'api', 'websocket'], true)) {
                if (empty($comp['port'])) {
                    throw new InvalidArgumentException("Networked component '{$cName}' ({$role}) requires a port.");
                }
                $this->urlSafetyValidator->assertSafeApplicationPort((int) $comp['port']);
                if (! empty($comp['health_path'])) {
                    $this->urlSafetyValidator->assertSafeHealthPath((string) $comp['health_path']);
                }
            }
        }

        $decodedArray['root_dir'] = $decodedArray['root_dir'] ?? '.';
        $decodedArray['services'] = $decodedArray['services'] ?? [];
        $decodedArray['components'] = $components;
        $decodedArray['required_env'] = $decodedArray['required_env'] ?? [];
        $decodedArray['persistent_paths'] = $decodedArray['persistent_paths'] ?? [];

        return $decodedArray;
    }

    private function assertFrameworkProfiles(string $framework, string $runtime, string $buildProfile, string $startProfile): void
    {
        $frameworks = (array) config('deploypilot.frameworks', []);
        if (! isset($frameworks[$framework])) {
            throw new InvalidArgumentException("Unsupported framework '{$framework}'.");
        }

        $allowedSpec = $frameworks[$framework];
        if (! in_array($runtime, $allowedSpec['runtimes'], true)) {
            throw new InvalidArgumentException("Runtime '{$runtime}' is not approved for framework '{$framework}'.");
        }
        if (! in_array($buildProfile, $allowedSpec['build_profiles'], true)) {
            throw new InvalidArgumentException("Build profile '{$buildProfile}' is not approved for framework '{$framework}'.");
        }
        if (! in_array($startProfile, $allowedSpec['start_profiles'], true)) {
            throw new InvalidArgumentException("Start profile '{$startProfile}' is not approved for framework '{$framework}'.");
        }
    }
}
