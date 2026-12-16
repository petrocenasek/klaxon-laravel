<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Support\Arr;
use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collectors\PackagesCollector;
use Klaxon\Laravel\Report\Packages\ComposerPackages;
use Klaxon\Laravel\Report\Packages\NpmPackages;
use Klaxon\Laravel\Tests\Concerns\BuildsReports;
use RuntimeException;

/**
 * Packages in the status report (ZADANI-STAV 3 "Balíčky", protocol 7.2, acceptance criterion 6): public = from
 * packagist.org / registry.npmjs.org, otherwise private and never passed on by the server; dev and direct flags;
 * without the root package and packages provided through replace/provide; npm package-lock v2 and v3.
 */
class ReportPackagesTest extends TestCase
{
    use BuildsReports;

    public function test_composer_packages_carry_public_dev_and_direct_flags(): void
    {
        $packages = (new ComposerPackages($this->fixtureApp('vendor/composer'), $this->fixtureApp()))->packages();

        $this->assertSame([
            ['ecosystem' => 'composer', 'name' => 'acme/billing', 'version' => '2.4.0', 'dev' => false, 'direct' => true, 'public' => false],
            ['ecosystem' => 'composer', 'name' => 'acme/forked-mailer', 'version' => 'dev-main', 'dev' => false, 'direct' => false, 'public' => false],
            ['ecosystem' => 'composer', 'name' => 'laravel/framework', 'version' => 'v12.40.2', 'dev' => false, 'direct' => true, 'public' => true],
            ['ecosystem' => 'composer', 'name' => 'phpunit/phpunit', 'version' => '11.5.2', 'dev' => true, 'direct' => true, 'public' => true],
            ['ecosystem' => 'composer', 'name' => 'sebastian/diff', 'version' => '6.0.2', 'dev' => true, 'direct' => false, 'public' => true],
            ['ecosystem' => 'composer', 'name' => 'symfony/console', 'version' => 'v7.3.1', 'dev' => false, 'direct' => false, 'public' => true],
        ], $packages, 'Private Packagist and a VCS fork are private; the root acme/shop and replaced illuminate/* are not packages.');
    }

    public function test_without_installed_json_replaced_provided_and_root_entries_of_installed_versions_are_left_out(): void
    {
        // What Composer\InstalledVersions holds: the root, replaced and provided names have no version of their own.
        $installedVersions = [
            'acme/shop' => ['pretty_version' => 'dev-main', 'version' => 'dev-main', 'dev_requirement' => false],
            'laravel/framework' => ['pretty_version' => 'v12.40.2', 'version' => '12.40.2.0', 'dev_requirement' => false],
            'illuminate/support' => ['dev_requirement' => false, 'replaced' => ['v12.40.2']],
            'psr/log-implementation' => ['dev_requirement' => false, 'provided' => ['1.0|2.0|3.0']],
            'phpunit/phpunit' => ['pretty_version' => '11.5.2', 'version' => '11.5.2.0', 'dev_requirement' => true],
        ];
        $missing = dirname($this->fallbackPath).DIRECTORY_SEPARATOR.'no-vendor';

        $packages = (new ComposerPackages($missing, $this->fixtureApp(), 'acme/shop', $installedVersions))->packages();

        $this->assertSame([
            ['ecosystem' => 'composer', 'name' => 'laravel/framework', 'version' => 'v12.40.2', 'dev' => false, 'direct' => true, 'public' => false],
            ['ecosystem' => 'composer', 'name' => 'phpunit/phpunit', 'version' => '11.5.2', 'dev' => true, 'direct' => true, 'public' => false],
        ], $packages, 'Without installed.json the origin is unknown - nothing is public.');
    }

    public function test_composer_packages_that_cannot_be_determined_at_all_are_an_error_not_an_empty_list(): void
    {
        $this->expectException(RuntimeException::class);

        (new ComposerPackages(null, null))->packages();
    }

    public function test_the_real_installation_is_found_through_installed_versions(): void
    {
        $packages = collect(ComposerPackages::fromInstalledVersions()->packages())->keyBy('name');

        // This repository: the root package klaxon/laravel requires illuminate/*, which laravel/framework replaces.
        $this->assertArrayNotHasKey('klaxon/laravel', $packages, 'The root package is left out.');
        $this->assertArrayNotHasKey('illuminate/support', $packages, 'A replaced package is left out.');
        $this->assertSame(['dev' => false, 'direct' => true, 'public' => true], Arr::only($packages['guzzlehttp/guzzle'], ['dev', 'direct', 'public']));
        $this->assertSame(['dev' => true, 'direct' => true, 'public' => true], Arr::only($packages['phpunit/phpunit'], ['dev', 'direct', 'public']));
        // It stands in for the required illuminate/* - so it is a production package, though not named directly.
        $this->assertFalse($packages['laravel/framework']['dev']);
        $this->assertFalse($packages['laravel/framework']['direct']);
    }

    public function test_npm_lock_v3_packages_carry_public_dev_and_direct_flags(): void
    {
        $this->assertSame($this->expectedNpm(), (new NpmPackages($this->fixtureApp('package-lock.json')))->packages());
    }

    public function test_npm_lock_v2_gives_the_same_packages_and_ignores_the_legacy_tree(): void
    {
        $lock = dirname(__DIR__).'/tests/Fixtures/report/package-lock-v2.json';

        $packages = (new NpmPackages($lock))->packages();

        $this->assertSame($this->expectedNpm(), $packages);
        $this->assertNotContains('left-pad', array_column($packages, 'name'), 'Only in the legacy "dependencies" tree.');
    }

    public function test_a_package_bundled_in_another_one_has_the_origin_of_the_package_it_lies_in(): void
    {
        $lock = tempnam(sys_get_temp_dir(), 'klaxon-lock');
        file_put_contents($lock, json_encode(['lockfileVersion' => 3, 'packages' => [
            '' => ['name' => 'app'],
            'node_modules/wasm' => ['version' => '1.0.0', 'resolved' => 'https://registry.npmjs.org/wasm/-/wasm-1.0.0.tgz'],
            'node_modules/wasm/node_modules/core' => ['version' => '1.1.0', 'inBundle' => true],
            'node_modules/wasm/node_modules/core/node_modules/tslib' => ['version' => '2.8.1', 'inBundle' => true],
            'node_modules/@acme/kit' => ['version' => '1.0.0', 'resolved' => 'https://npm.acme.example/kit.tgz'],
            'node_modules/@acme/kit/node_modules/@acme/secret' => ['version' => '1.0.0', 'inBundle' => true],
            'node_modules/unknown-origin' => ['version' => '1.0.0'],
        ]]));

        try {
            $public = array_column((new NpmPackages($lock))->packages(), 'public', 'name');
        } finally {
            unlink($lock);
        }

        $this->assertSame(['@acme/kit' => false, '@acme/secret' => false, 'core' => true, 'tslib' => true, 'unknown-origin' => false, 'wasm' => true], $public);
    }

    public function test_a_missing_or_an_older_npm_lock_sends_no_npm_packages(): void
    {
        $directory = dirname($this->fallbackPath);
        @mkdir($directory, 0775, true);
        file_put_contents($directory.'/lock-v1.json', json_encode([
            'lockfileVersion' => 1,
            'dependencies' => ['axios' => ['version' => '1.7.9', 'resolved' => 'https://registry.npmjs.org/axios/-/axios-1.7.9.tgz']],
        ]));

        $this->assertSame([], (new NpmPackages($directory.'/missing.json'))->packages());
        $this->assertSame([], (new NpmPackages($directory.'/lock-v1.json'))->packages());
    }

    public function test_the_report_takes_npm_from_base_path_unless_configured(): void
    {
        $this->app->bind(ComposerPackages::class, fn () => new ComposerPackages($this->fixtureApp('vendor/composer'), $this->fixtureApp()));
        $this->app->setBasePath($this->fixtureApp());

        $packages = $this->app->make(PackagesCollector::class)->collect(new Backends($this->app, microtime(true) + 5));

        $this->assertSame(8, collect($packages)->where('ecosystem', 'npm')->count(), 'base_path("package-lock.json") by default.');
    }

    public function test_over_5000_packages_development_ones_go_first(): void
    {
        $packages = [];
        for ($i = 0; $i < 5200; $i++) {
            $packages[] = ['ecosystem' => 'npm', 'name' => 'pkg-'.$i, 'version' => '1.0.0', 'dev' => $i % 2 === 0, 'direct' => false, 'public' => true];
        }

        $limited = PackagesCollector::limit($packages);

        $this->assertCount(5000, $limited);
        $this->assertSame(2600, collect($limited)->where('dev', false)->count(), 'Every production package stays.');
    }

    /** @return list<array<string, mixed>> */
    private function expectedNpm(): array
    {
        return [
            // A private registry - with credentials in the URL that never leave the application.
            ['ecosystem' => 'npm', 'name' => '@acme/ui', 'version' => '2.1.0', 'dev' => false, 'direct' => true, 'public' => false],
            ['ecosystem' => 'npm', 'name' => 'axios', 'version' => '1.7.9', 'dev' => false, 'direct' => true, 'public' => true],
            ['ecosystem' => 'npm', 'name' => 'esbuild', 'version' => '0.21.5', 'dev' => true, 'direct' => false, 'public' => true],
            // The same package in two versions; 1.15.9 installed twice is one entry.
            ['ecosystem' => 'npm', 'name' => 'follow-redirects', 'version' => '1.15.6', 'dev' => true, 'direct' => false, 'public' => true],
            ['ecosystem' => 'npm', 'name' => 'follow-redirects', 'version' => '1.15.9', 'dev' => false, 'direct' => false, 'public' => true],
            // From git, not from the registry.
            ['ecosystem' => 'npm', 'name' => 'git-dep', 'version' => '1.0.0', 'dev' => false, 'direct' => true, 'public' => false],
            // Installed under the alias my-lodash: reported under its real name, direct through the alias.
            ['ecosystem' => 'npm', 'name' => 'lodash', 'version' => '4.17.21', 'dev' => false, 'direct' => true, 'public' => true],
            ['ecosystem' => 'npm', 'name' => 'vite', 'version' => '5.4.0', 'dev' => true, 'direct' => true, 'public' => true],
            // The workspace package local-ui (source and link) is the application's own code - not a package.
        ];
    }
}
