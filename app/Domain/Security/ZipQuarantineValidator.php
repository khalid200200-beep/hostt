<?php

declare(strict_types=1);

namespace App\Domain\Security;

use ZipArchive;

class ZipQuarantineValidator
{
    private const INSPECTABLE_METADATA_BASENAMES = [
        'deploypilot.json',
        'Dockerfile',
        'docker-compose.yml',
        'docker-compose.yaml',
        'package.json',
        'package-lock.json',
        'pnpm-lock.yaml',
        'yarn.lock',
        'angular.json',
        'composer.json',
        'composer.lock',
        'artisan',
        'wp-config.php',
        'wp-config-sample.php',
        'wp-login.php',
        'requirements.txt',
        'pyproject.toml',
        'manage.py',
        'main.py',
        'app.py',
        'wsgi.py',
        'go.mod',
        'main.go',
        'pom.xml',
        'Program.cs',
        'index.html',
        '.env.example',
        'vite.config.ts',
        'vite.config.js',
        'vite.config.mjs',
        'next.config.js',
        'next.config.mjs',
        'next.config.ts',
    ];

    /**
     * Inspect a quarantined ZIP archive strictly via central directory & bounded memory streams.
     * NEVER extracts files to the filesystem and NEVER executes any archive content.
     */
    public function validateArchive(string $absolutePath): ZipValidationReport
    {
        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            return $this->reject(0, '', 'ZIP_NOT_FOUND', 'Quarantined archive file does not exist.');
        }

        $compressedBytes = (int) filesize($absolutePath);
        $sha256 = (string) hash_file('sha256', $absolutePath);

        $cfg = (function_exists('app') && app()->bound('config'))
            ? (array) config('deploypilot.quarantine', [])
            : [];

        $maxCompressed = (int) ($cfg['max_compressed_bytes'] ?? 52428800);
        $maxUncompressed = (int) ($cfg['max_uncompressed_bytes'] ?? 262144000);
        $maxSingleFile = (int) ($cfg['max_single_file_bytes'] ?? 26214400);
        $maxFiles = (int) ($cfg['max_file_count'] ?? 5000);
        $maxRatio = (float) ($cfg['max_compression_ratio'] ?? 100.0);
        $maxSeconds = (int) ($cfg['max_validation_seconds'] ?? 10);
        $forbiddenNested = (array) ($cfg['forbidden_nested_extensions'] ?? ['zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'rar', '7z', 'phar']);

        if ($compressedBytes <= 0) {
            return $this->reject($compressedBytes, $sha256, 'ZIP_EMPTY_FILE', 'Uploaded file is empty.');
        }

        if ($compressedBytes > $maxCompressed) {
            return $this->reject($compressedBytes, $sha256, 'ZIP_MAX_COMPRESSED_SIZE_EXCEEDED', "Archive exceeds maximum compressed size ({$maxCompressed} bytes).");
        }

        // Verify PKZIP magic header before opening
        $fh = fopen($absolutePath, 'rb');
        $magic = $fh ? fread($fh, 4) : '';
        if ($fh) {
            fclose($fh);
        }
        if ($magic !== "PK\x03\x04") {
            return $this->reject($compressedBytes, $sha256, 'ZIP_INVALID_FORMAT', 'File does not have a valid ZIP header.');
        }

        $zip = new ZipArchive();
        $openResult = $zip->open($absolutePath, ZipArchive::RDONLY);
        if ($openResult !== true) {
            return $this->reject($compressedBytes, $sha256, 'ZIP_CORRUPTED', 'Unable to parse ZIP central directory.');
        }

        $startedAt = microtime(true);
        $numEntries = $zip->numFiles;

        if ($numEntries <= 0) {
            $zip->close();

            return $this->reject($compressedBytes, $sha256, 'ZIP_NO_ENTRIES', 'ZIP archive contains zero entries.');
        }

        if ($numEntries > $maxFiles) {
            $zip->close();

            return $this->reject($compressedBytes, $sha256, 'ZIP_MAX_FILES_EXCEEDED', "Archive contains {$numEntries} entries, exceeding limit of {$maxFiles}.");
        }

        $totalUncompressed = 0;
        $entries = [];
        $metadataFiles = [];
        $warnings = [];

        try {
            for ($i = 0; $i < $numEntries; $i++) {
                if ((microtime(true) - $startedAt) > $maxSeconds) {
                    return $this->reject($compressedBytes, $sha256, 'ZIP_VALIDATION_TIMEOUT', 'Archive validation exceeded processing time budget.');
                }

                $stat = $zip->statIndex($i);
                if (! is_array($stat) || ! isset($stat['name'])) {
                    return $this->reject($compressedBytes, $sha256, 'ZIP_MALFORMED_ENTRY', "Malformed ZIP entry at index {$i}.");
                }

                $rawName = (string) $stat['name'];

                // Block null bytes, control chars, Windows drive letters, absolute paths, and backslashes traversal
                if ($rawName === '' || preg_match('/[\x00-\x1F]/', $rawName)) {
                    return $this->reject($compressedBytes, $sha256, 'ZIP_CONTROL_CHARS_FORBIDDEN', 'Archive entry contains control or null characters.');
                }

                if (str_starts_with($rawName, '/') || str_starts_with($rawName, '\\') || preg_match('/^[A-Za-z]:/', $rawName)) {
                    return $this->reject($compressedBytes, $sha256, 'ZIP_ABSOLUTE_PATH_FORBIDDEN', "Absolute path detected in archive entry: {$rawName}");
                }

                $normalized = str_replace('\\', '/', $rawName);
                $segments = explode('/', rtrim($normalized, '/'));
                foreach ($segments as $seg) {
                    if ($seg === '..') {
                        return $this->reject($compressedBytes, $sha256, 'ZIP_PATH_TRAVERSAL_DETECTED', "Zip Slip path traversal detected: {$rawName}");
                    }
                }

                // Check Unix external attributes for symlinks, block/char devices, FIFOs, sockets
                $opsys = 0;
                $attr = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attr)) {
                    $unixMode = ($attr >> 16) & 0170000;
                    if ($unixMode === 0120000) {
                        return $this->reject($compressedBytes, $sha256, 'ZIP_SYMLINK_FORBIDDEN', "Symbolic link entry is forbidden: {$normalized}");
                    }
                    if (in_array($unixMode, [0060000, 0020000, 0010000, 0140000], true)) {
                        return $this->reject($compressedBytes, $sha256, 'ZIP_SPECIAL_DEVICE_FORBIDDEN', "Device/FIFO/Socket special file is forbidden: {$normalized}");
                    }
                }

                $entrySize = (int) ($stat['size'] ?? 0);
                $compSize = max(1, (int) ($stat['comp_size'] ?? 1));

                if ($entrySize < 0 || $entrySize > $maxSingleFile) {
                    return $this->reject($compressedBytes, $sha256, 'ZIP_SINGLE_FILE_TOO_LARGE', "File '{$normalized}' exceeds single-file uncompressed limit.");
                }

                $totalUncompressed += $entrySize;
                if ($totalUncompressed > $maxUncompressed) {
                    return $this->reject($compressedBytes, $sha256, 'ZIP_BOMB_UNCOMPRESSED_LIMIT', 'Cumulative uncompressed size exceeds zip-bomb protection threshold.');
                }

                // Zip-bomb high compression ratio detection on non-tiny files (> 64 KiB uncompressed)
                if ($entrySize > 65536 && (($entrySize / $compSize) > $maxRatio)) {
                    return $this->reject($compressedBytes, $sha256, 'ZIP_BOMB_RATIO_EXCEEDED', "Suspicious compression ratio detected in '{$normalized}'.");
                }

                // Skip directory entries for file checks
                if (str_ends_with($normalized, '/')) {
                    continue;
                }

                // Reject forbidden VCS / secret / bloat paths
                $lowerPath = strtolower($normalized);
                $basename = basename($normalized);
                $lowerBase = strtolower($basename);

                if ($lowerBase === '.env' || preg_match('#(?:^|/)\.env\.(?:local|production|prod|staging)$#', $lowerPath)) {
                    return $this->reject($compressedBytes, $sha256, 'ZIP_DOTENV_SECRET_FILE_FORBIDDEN', "Archive must not include '{$normalized}'. Configure secrets via DeployPilot Environment settings.");
                }

                if (str_starts_with($lowerPath, '.git/') || str_contains($lowerPath, '/.git/')) {
                    return $this->reject($compressedBytes, $sha256, 'ZIP_GIT_DIR_FORBIDDEN', 'Archive must not contain .git repository metadata.');
                }

                if (str_starts_with($lowerPath, 'node_modules/') || str_contains($lowerPath, '/node_modules/')) {
                    return $this->reject($compressedBytes, $sha256, 'ZIP_NODE_MODULES_FORBIDDEN', 'Archive must exclude node_modules; include lockfiles instead.');
                }

                // Reject nested archives in MVP (including multi-part .tar.gz)
                $ext = strtolower(pathinfo($lowerBase, PATHINFO_EXTENSION));
                if (in_array($ext, $forbiddenNested, true) || str_ends_with($lowerBase, '.tar.gz')) {
                    return $this->reject($compressedBytes, $sha256, 'ZIP_NESTED_ARCHIVE_FORBIDDEN', "Nested archives are forbidden in MVP: {$normalized}");
                }

                $entries[] = $normalized;

                // Reject unrestricted Docker Compose files attempting privileged/host escapes
                if (in_array($lowerBase, ['docker-compose.yml', 'docker-compose.yaml', 'compose.yml', 'compose.yaml'], true)) {
                    return $this->reject(
                        $compressedBytes,
                        $sha256,
                        'ZIP_UNRESTRICTED_COMPOSE_FORBIDDEN',
                        "Unrestricted Docker Compose file '{$normalized}' is forbidden. Declare multi-service components in deploypilot.json instead."
                    );
                }

                // Scan small text files (<= 128 KiB) in memory for leaked private keys or live secret keys
                if ($entrySize > 0 && $entrySize <= 131072 && $this->isScannableTextExtension($ext, $lowerBase)) {
                    $content = $zip->getFromIndex($i, 131072);
                    if (is_string($content)) {
                        $leak = $this->detectEmbeddedHighConfidenceSecret($content);
                        if ($leak !== null) {
                            return $this->reject(
                                $compressedBytes,
                                $sha256,
                                'ZIP_EMBEDDED_SECRET_DETECTED',
                                "High-confidence secret ({$leak}) found inside '{$normalized}'. Remove secrets from source before uploading."
                            );
                        }

                        if ((in_array($basename, self::INSPECTABLE_METADATA_BASENAMES, true) || $ext === 'csproj') && count($metadataFiles) < 80) {
                            $metadataFiles[$normalized] = $content;
                        }
                    }
                }
            }
        } finally {
            $zip->close();
        }

        if ($entries === []) {
            return $this->reject($compressedBytes, $sha256, 'ZIP_NO_REGULAR_FILES', 'Archive contains directories only and no deployable files.');
        }

        return new ZipValidationReport(
            valid: true,
            compressedBytes: $compressedBytes,
            uncompressedBytes: $totalUncompressed,
            fileCount: count($entries),
            sha256Digest: $sha256,
            entries: $entries,
            metadataFiles: $metadataFiles,
            warnings: $warnings,
        );
    }

    private function isScannableTextExtension(string $ext, string $lowerBase): bool
    {
        if (in_array($lowerBase, ['artisan', '.env.example', 'dockerfile', 'go.mod'], true)) {
            return true;
        }

        return in_array($ext, [
            'json', 'js', 'jsx', 'ts', 'tsx', 'mjs', 'cjs', 'php', 'html', 'css', 'yml', 'yaml', 'toml', 'md', 'pem', 'key', 'env', 'conf', 'lock',
            'py', 'go', 'xml', 'csproj', 'cs', 'java', 'txt', 'mod',
        ], true);
    }

    private function detectEmbeddedHighConfidenceSecret(string $content): ?string
    {
        if (preg_match('/-----BEGIN (?:RSA |OPENSSH |EC |DSA )?PRIVATE KEY-----/', $content)) {
            return 'Private Key PEM Block';
        }
        if (preg_match('/\b(?:sk_live|rk_live)_[A-Za-z0-9]{16,}\b/', $content)) {
            return 'Live Payment Gateway Secret Key';
        }
        if (preg_match('/\b(?:ghp|github_pat)_[A-Za-z0-9_]{20,}\b/', $content)) {
            return 'GitHub Personal Access Token';
        }
        if (preg_match('/\bAKIA[0-9A-Z]{16}\b/', $content)) {
            return 'AWS Access Key ID';
        }

        return null;
    }

    private function reject(int $compressedBytes, string $sha256, string $code, string $reason): ZipValidationReport
    {
        return new ZipValidationReport(
            valid: false,
            compressedBytes: $compressedBytes,
            uncompressedBytes: 0,
            fileCount: 0,
            sha256Digest: $sha256,
            rejectionCode: $code,
            rejectionReason: $reason,
        );
    }
}
