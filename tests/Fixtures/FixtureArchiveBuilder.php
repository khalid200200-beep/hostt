<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use ZipArchive;

class FixtureArchiveBuilder
{
    /**
     * Build a ZIP archive from a dictionary of path => content entries, optionally setting custom Unix external attributes.
     *
     * @param  array<string, string>  $files
     * @param  array<string, int>  $unixModesByPath
     */
    public static function createZipFromMap(array $files, array $unixModesByPath = []): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'dp_fix_').'.zip';
        $zip = new ZipArchive();
        $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $path => $content) {
            $zip->addFromString($path, $content);
            if (isset($unixModesByPath[$path])) {
                $zip->setExternalAttributesName(
                    $path,
                    ZipArchive::OPSYS_UNIX,
                    ($unixModesByPath[$path] & 0xFFFF) << 16
                );
            }
        }

        $zip->close();

        return $tmp;
    }

    /**
     * Package one of the 5 clean synthetic MVP framework fixture directories stored in tests/Fixtures/{name}.
     */
    public static function buildValidFixtureZip(string $fixtureName): string
    {
        $baseDir = base_path("tests/Fixtures/{$fixtureName}");
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($baseDir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $fileInfo) {
            /** @var \SplFileInfo $fileInfo */
            if ($fileInfo->isFile()) {
                $rel = ltrim(str_replace($baseDir, '', $fileInfo->getPathname()), '/\\');
                $rel = str_replace('\\', '/', $rel);
                $files[$rel] = (string) file_get_contents($fileInfo->getPathname());
            }
        }

        return self::createZipFromMap($files);
    }
}
