<?php

namespace App\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class AppRelease
{
    public static function current(): string
    {
        $stored = self::stored();

        if ($stored !== null) {
            return $stored;
        }

        return self::remember();
    }

    public static function remember(): string
    {
        $version = self::scan();
        $path = self::path();
        $directory = dirname($path);

        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        file_put_contents($path, $version, LOCK_EX);

        return $version;
    }

    public static function path(): string
    {
        return base_path('bootstrap/cache/app-release');
    }

    private static function stored(): ?string
    {
        $path = self::path();

        if (! is_file($path)) {
            return null;
        }

        $version = trim((string) file_get_contents($path));

        return $version !== '' ? $version : null;
    }

    private static function scan(): string
    {
        $latest = 0;
        $bytes = 0;
        $count = 0;

        foreach ([app_path(), resource_path('views'), base_path('routes')] as $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($files as $file) {
                if (! $file->isFile()) {
                    continue;
                }

                $count++;
                $bytes += $file->getSize();
                $latest = max($latest, $file->getMTime());
            }
        }

        foreach ([public_path('sw.js'), public_path('pwa.js'), public_path('build/manifest.json')] as $path) {
            if (! is_file($path)) {
                continue;
            }

            $count++;
            $bytes += filesize($path);
            $latest = max($latest, (int) filemtime($path));
        }

        return $latest.'-'.$count.'-'.$bytes;
    }
}
