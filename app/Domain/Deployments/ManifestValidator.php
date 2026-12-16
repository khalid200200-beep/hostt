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
     * Parse and validate deploypilot.json strictly against contracts/manifest.schema.json and framework profile compatibility.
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

        // Cross-check port and health_path with UrlSafetyValidator
        $this->urlSafetyValidator->assertSafeApplicationPort((int) $decodedArray['port']);
        $this->urlSafetyValidator->assertSafeHealthPath((string) $decodedArray['health_path']);

        if (isset($decodedArray['root_dir']) && str_contains((string) $decodedArray['root_dir'], '..')) {
            throw new InvalidArgumentException('Manifest root_dir must not contain path traversal.');
        }

        // Cross-check framework <-> runtime / build_profile / start_profile compatibility
        $framework = (string) $decodedArray['framework'];
        $frameworks = (array) config('deploypilot.frameworks', []);
        if (! isset($frameworks[$framework])) {
            throw new InvalidArgumentException("Unsupported framework '{$framework}'.");
        }

        $allowedSpec = $frameworks[$framework];
        if (! in_array($decodedArray['runtime'], $allowedSpec['runtimes'], true)) {
            throw new InvalidArgumentException("Runtime '{$decodedArray['runtime']}' is not approved for framework '{$framework}'.");
        }
        if (! in_array($decodedArray['build_profile'], $allowedSpec['build_profiles'], true)) {
            throw new InvalidArgumentException("Build profile '{$decodedArray['build_profile']}' is not approved for framework '{$framework}'.");
        }
        if (! in_array($decodedArray['start_profile'], $allowedSpec['start_profiles'], true)) {
            throw new InvalidArgumentException("Start profile '{$decodedArray['start_profile']}' is not approved for framework '{$framework}'.");
        }

        $decodedArray['root_dir'] = $decodedArray['root_dir'] ?? '.';
        $decodedArray['services'] = $decodedArray['services'] ?? [];
        $decodedArray['required_env'] = $decodedArray['required_env'] ?? [];
        $decodedArray['persistent_paths'] = $decodedArray['persistent_paths'] ?? [];

        return $decodedArray;
    }
}
