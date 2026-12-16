<?php

namespace Klaxon\Laravel\Report\Packages;

use Composer\InstalledVersions;
use Klaxon\Laravel\Report\Safely;
use ReflectionClass;
use RuntimeException;

/**
 * Installed Composer packages (spec ZADANI-STAV 3, protocol 7.2) from vendor/composer/installed.json - only packages
 * that are really installed, so neither the root package nor packages provided through "replace"/"provide" (which
 * have no version of their own) appear. Public = installed from packagist.org (its notification-url); dev = only
 * required by require-dev; direct = listed in the root composer.json.
 *
 * The vendor directory is found through Composer\InstalledVersions, not base_path(): in a monorepo vendor/ may lie
 * elsewhere. Without installed.json the list comes from InstalledVersions alone, then all as non-public (origin unknown).
 * Repository URLs and dist URLs are never read into the result.
 */
final class ComposerPackages
{
    /** installed.json of a large application has a few MB. */
    private const MAX_BYTES = 32 * 1024 * 1024;

    /**
     * @param  string|null  $composerDir  vendor/composer (with installed.json)
     * @param  string|null  $rootDir  directory of the root composer.json
     * @param  array<string, array<string, mixed>>|null  $installedVersions  InstalledVersions data ("versions")
     */
    public function __construct(
        private readonly ?string $composerDir,
        private readonly ?string $rootDir,
        private readonly ?string $rootName = null,
        private readonly ?array $installedVersions = null,
    ) {}

    public static function fromInstalledVersions(): self
    {
        if (! class_exists(InstalledVersions::class)) {
            return new self(null, null);
        }

        $file = (new ReflectionClass(InstalledVersions::class))->getFileName();
        $root = InstalledVersions::getRootPackage();
        $data = InstalledVersions::getAllRawData()[0]['versions'] ?? null;
        $rootPath = is_string($root['install_path'] ?? null) ? realpath($root['install_path']) : false;

        return new self(
            is_string($file) ? dirname($file) : null,
            is_string($rootPath) ? $rootPath : null,
            is_string($root['name'] ?? null) ? $root['name'] : null,
            is_array($data) ? $data : null,
        );
    }

    /**
     * @return list<array{ecosystem: string, name: string, version: string, dev: bool, direct: bool, public: bool}>
     *
     * @throws RuntimeException when the installed packages cannot be determined at all
     */
    public function packages(): array
    {
        [$rootName, $direct] = $this->root();
        $installed = $this->installedJson();

        $packages = [];
        if ($installed !== null) {
            $devNames = $installed['dev'];
            foreach ($installed['packages'] as $package) {
                $name = $package['name'] ?? null;
                $version = $package['version'] ?? null;
                if (! is_string($name) || ! is_string($version) || ! $this->valid($name, $version) || $name === $rootName) {
                    continue;
                }

                $dev = $devNames !== null
                    ? isset($devNames[$name])
                    : (bool) ($this->installedVersions[$name]['dev_requirement'] ?? false);

                $packages[$name] = $this->package($name, $version, $dev, isset($direct[strtolower($name)]), $this->fromPackagist($package['notification-url'] ?? null));
            }
        } elseif ($this->installedVersions !== null) {
            foreach ($this->installedVersions as $name => $package) {
                // Replaced and provided packages have no version of their own - they are not installed.
                $version = is_array($package) ? ($package['pretty_version'] ?? null) : null;
                if (! is_string($name) || ! is_string($version) || ! $this->valid($name, $version) || $name === $rootName) {
                    continue;
                }

                $packages[$name] = $this->package($name, $version, (bool) ($package['dev_requirement'] ?? false), isset($direct[strtolower($name)]), false);
            }
        } else {
            throw new RuntimeException('The installed Composer packages cannot be determined.');
        }

        ksort($packages);

        return array_values($packages);
    }

    /** @return array{0: string|null, 1: array<string, true>} root package name and its direct requirements */
    private function root(): array
    {
        $direct = [];
        $name = $this->rootName;

        $data = $this->rootDir !== null ? $this->json($this->rootDir.DIRECTORY_SEPARATOR.'composer.json', 1024 * 1024) : null;
        if (is_array($data)) {
            $name ??= is_string($data['name'] ?? null) ? $data['name'] : null;
            foreach (['require', 'require-dev'] as $section) {
                foreach (is_array($data[$section] ?? null) ? array_keys($data[$section]) : [] as $requirement) {
                    $direct[strtolower((string) $requirement)] = true;
                }
            }
        }

        return [$name, $direct];
    }

    /** @return array{packages: list<array<string, mixed>>, dev: array<string, true>|null}|null */
    private function installedJson(): ?array
    {
        if ($this->composerDir === null) {
            return null;
        }

        $data = $this->json($this->composerDir.DIRECTORY_SEPARATOR.'installed.json', self::MAX_BYTES);
        if (! is_array($data)) {
            return null;
        }

        // Composer 2: {"packages": [...], "dev-package-names": [...]}; Composer 1: a plain list without dev info.
        if (array_is_list($data)) {
            return ['packages' => array_values(array_filter($data, 'is_array')), 'dev' => null];
        }

        if (! is_array($data['packages'] ?? null)) {
            return null;
        }

        $dev = null;
        if (is_array($data['dev-package-names'] ?? null)) {
            $dev = [];
            foreach ($data['dev-package-names'] as $name) {
                if (is_string($name)) {
                    $dev[$name] = true;
                }
            }
        }

        return ['packages' => array_values(array_filter($data['packages'], 'is_array')), 'dev' => $dev];
    }

    private function fromPackagist(mixed $notificationUrl): bool
    {
        if (! is_string($notificationUrl)) {
            return false;
        }

        $host = parse_url($notificationUrl, PHP_URL_HOST);

        return is_string($host) && strtolower($host) === 'packagist.org';
    }

    private function valid(string $name, string $version): bool
    {
        return $name !== '' && strlen($name) <= 255 && str_contains($name, '/') && $version !== '' && strlen($version) <= 255;
    }

    /** @return array{ecosystem: string, name: string, version: string, dev: bool, direct: bool, public: bool} */
    private function package(string $name, string $version, bool $dev, bool $direct, bool $public): array
    {
        return ['ecosystem' => 'composer', 'name' => $name, 'version' => $version, 'dev' => $dev, 'direct' => $direct, 'public' => $public];
    }

    private function json(string $file, int $maxBytes): mixed
    {
        $content = Safely::read($file, $maxBytes);

        return $content === null ? null : json_decode($content, true);
    }
}
