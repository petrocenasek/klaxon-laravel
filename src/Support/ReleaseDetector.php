<?php

namespace Klaxon\Laravel\Support;

use Composer\InstalledVersions;
use Throwable;

/**
 * Application version (spec 7.2): KLAXON_RELEASE, otherwise the "version" field in composer.json, otherwise the version
 * of Composer's root package, otherwise a short hash from .git/HEAD, otherwise the commit Composer installed from,
 * otherwise null.
 *
 * The root package (Composer's runtime API) covers monorepos where the application's base path is not where
 * composer.json lives - e.g. projects/<name> next to a shared vendor/ - and images built without .git.
 */
final class ReleaseDetector
{
    /**
     * @param  array<string, mixed>|null  $rootPackage  Composer's root package; null = read it from InstalledVersions
     */
    public static function detect(?string $configured, string $basePath, ?array $rootPackage = null): ?string
    {
        try {
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }

            $rootPackage ??= self::rootPackage();

            return self::fromComposer($basePath)
                ?? self::rootVersion($rootPackage)
                ?? self::fromGit($basePath)
                ?? self::shortHash($rootPackage['reference'] ?? null);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed> */
    private static function rootPackage(): array
    {
        return class_exists(InstalledVersions::class) ? InstalledVersions::getRootPackage() : [];
    }

    /**
     * A real version of the root package - from its "version" field or the tag it was installed from. Branches
     * ("dev-main", "1.x-dev") and Composer's placeholder for a missing version say nothing about the release.
     *
     * @param  array<string, mixed>  $rootPackage
     */
    private static function rootVersion(array $rootPackage): ?string
    {
        $version = $rootPackage['pretty_version'] ?? null;

        if (! is_string($version) || trim($version) === '') {
            return null;
        }

        $version = trim($version);
        if (str_starts_with($version, 'dev-') || str_ends_with($version, '-dev') || str_contains($version, 'no-version-set')) {
            return null;
        }

        return $version;
    }

    private static function shortHash(mixed $hash): ?string
    {
        return is_string($hash) && preg_match('/^[0-9a-f]{7,64}$/i', trim($hash)) === 1 ? substr(strtolower(trim($hash)), 0, 7) : null;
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

        return self::shortHash($hash);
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
