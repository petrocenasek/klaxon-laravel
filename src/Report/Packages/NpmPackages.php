<?php

namespace Klaxon\Laravel\Report\Packages;

use Klaxon\Laravel\Report\Safely;
use RuntimeException;

/**
 * npm packages from package-lock.json, lockfileVersion 2 and 3 (spec ZADANI-STAV 3, protocol 7.2). Public = resolved
 * from registry.npmjs.org; dev = only in the devDependencies tree; direct = a top-level package the root package.json
 * depends on. The same package may be installed in several versions; identical name and version are merged.
 * Workspace sources and links are the application's own code, not packages. URLs are never read into the result.
 *
 * Missing file or an older format = no npm packages. An unreadable or broken file throws - the collector then leaves
 * all packages out, so the server keeps what it has instead of seeing every npm package as removed.
 */
final class NpmPackages
{
    /** Decoding takes several times the file size in memory - and a poke runs within the web memory_limit. */
    private const MAX_BYTES = 8 * 1024 * 1024;

    private const PREFIX = 'node_modules/';

    public function __construct(private readonly string $lockFile) {}

    /**
     * @return list<array{ecosystem: string, name: string, version: string, dev: bool, direct: bool, public: bool}>
     *
     * @throws RuntimeException
     */
    public function packages(): array
    {
        if (! @is_file($this->lockFile)) {
            return [];
        }

        $content = Safely::read($this->lockFile, self::MAX_BYTES);
        $lock = $content === null ? null : json_decode($content, true);
        if (! is_array($lock)) {
            throw new RuntimeException('package-lock.json cannot be read.');
        }

        if (! in_array($lock['lockfileVersion'] ?? null, [2, 3], true) || ! is_array($lock['packages'] ?? null)) {
            return [];
        }

        $direct = $this->rootDependencies($lock['packages'][''] ?? null);

        $found = [];
        foreach ($lock['packages'] as $path => $entry) {
            if (! is_string($path) || ! is_array($entry) || ($entry['link'] ?? false) === true) {
                continue;
            }

            // "packages/app" (a workspace source) is not installed from anywhere.
            $position = strrpos($path, self::PREFIX);
            if ($position === false) {
                continue;
            }

            $installedAs = substr($path, $position + strlen(self::PREFIX));
            // An alias ("my-alias": "npm:lodash@4") is installed under its alias, the entry names the real package.
            $name = is_string($entry['name'] ?? null) && $entry['name'] !== '' ? $entry['name'] : $installedAs;
            $version = $entry['version'] ?? null;
            if (! is_string($version) || $version === '' || strlen($version) > 255 || $name === '' || strlen($name) > 214) {
                continue;
            }

            $package = [
                'ecosystem' => 'npm',
                'name' => $name,
                'version' => $version,
                'dev' => ($entry['dev'] ?? false) === true,
                'direct' => $position === 0 && isset($direct[$installedAs]),
                'public' => $this->fromRegistry($entry['resolved'] ?? null),
            ];

            $key = $name."\0".$version;
            if (isset($found[$key])) {
                // The same version in several places: dev only if dev everywhere, public only if public everywhere.
                $found[$key]['dev'] = $found[$key]['dev'] && $package['dev'];
                $found[$key]['direct'] = $found[$key]['direct'] || $package['direct'];
                $found[$key]['public'] = $found[$key]['public'] && $package['public'];
            } else {
                $found[$key] = $package;
            }
        }

        ksort($found);

        return array_values($found);
    }

    /** @return array<string, true> */
    private function rootDependencies(mixed $root): array
    {
        $names = [];
        if (! is_array($root)) {
            return $names;
        }

        foreach (['dependencies', 'devDependencies', 'optionalDependencies', 'peerDependencies'] as $section) {
            foreach (is_array($root[$section] ?? null) ? array_keys($root[$section]) : [] as $name) {
                $names[(string) $name] = true;
            }
        }

        return $names;
    }

    private function fromRegistry(mixed $resolved): bool
    {
        if (! is_string($resolved)) {
            return false;
        }

        $parts = parse_url($resolved);

        return is_array($parts)
            && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
            && strtolower((string) ($parts['host'] ?? '')) === 'registry.npmjs.org';
    }
}
