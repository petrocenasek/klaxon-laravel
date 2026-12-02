<?php

namespace Klaxon\Laravel\Support;

use Throwable;

/**
 * Application version (spec 7.2): KLAXON_RELEASE, otherwise the "version" field in composer.json, otherwise a short
 * hash from .git/HEAD, otherwise null.
 */
final class ReleaseDetector
{
    public static function detect(?string $configured, string $basePath): ?string
    {
        try {
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }

            return self::fromComposer($basePath) ?? self::fromGit($basePath);
        } catch (Throwable) {
            return null;
        }
    }

    private static function fromComposer(string $basePath): ?string
    {
        $file = $basePath.DIRECTORY_SEPARATOR.'composer.json';
        if (! is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);
        $version = is_array($data) ? ($data['version'] ?? null) : null;

        return is_string($version) && trim($version) !== '' ? trim($version) : null;
    }

    private static function fromGit(string $basePath): ?string
    {
        $git = $basePath.DIRECTORY_SEPARATOR.'.git';
        $headFile = $git.DIRECTORY_SEPARATOR.'HEAD';
        if (! is_file($headFile)) {
            return null;
        }

        $head = trim((string) file_get_contents($headFile));

        if (str_starts_with($head, 'ref:')) {
            $ref = trim(substr($head, 4));
            $refFile = $git.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $ref);
            $hash = is_file($refFile) ? trim((string) file_get_contents($refFile)) : self::fromPackedRefs($git, $ref);
        } else {
            $hash = $head;
        }

        return is_string($hash) && preg_match('/^[0-9a-f]{7,64}$/i', $hash) === 1 ? substr(strtolower($hash), 0, 7) : null;
    }

    private static function fromPackedRefs(string $git, string $ref): ?string
    {
        $file = $git.DIRECTORY_SEPARATOR.'packed-refs';
        if (! is_file($file)) {
            return null;
        }

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $parts = explode(' ', trim($line), 2);
            if (count($parts) === 2 && $parts[1] === $ref) {
                return $parts[0];
            }
        }

        return null;
    }
}
