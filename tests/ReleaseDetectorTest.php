<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Filesystem\Filesystem;
use Klaxon\Laravel\Support\ReleaseDetector;
use PHPUnit\Framework\TestCase as PlainTestCase;

/**
 * Release (spec 7.2): KLAXON_RELEASE, otherwise "version" from composer.json, otherwise the version of Composer's root
 * package (monorepos with the application below the shared vendor/), otherwise a short hash from .git/HEAD, otherwise
 * the commit Composer installed from, otherwise null.
 */
class ReleaseDetectorTest extends PlainTestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir().DIRECTORY_SEPARATOR.'klaxon-release-'.bin2hex(random_bytes(4));
        mkdir($this->base.'/.git/refs/heads', 0775, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->base);
    }

    public function test_the_configured_release_wins(): void
    {
        file_put_contents($this->base.'/composer.json', '{"version": "1.0.29"}');

        $this->assertSame('2.0.0', ReleaseDetector::detect(' 2.0.0 ', $this->base));
    }

    public function test_the_version_from_composer_json_comes_next(): void
    {
        file_put_contents($this->base.'/composer.json', '{"name": "app", "version": "1.0.29"}');
        file_put_contents($this->base.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->base.'/.git/refs/heads/main', "66c9547aa0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5\n");

        $this->assertSame('1.0.29', ReleaseDetector::detect(null, $this->base));
    }

    public function test_then_the_short_hash_of_the_checked_out_branch(): void
    {
        file_put_contents($this->base.'/composer.json', '{"name": "app"}');
        file_put_contents($this->base.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->base.'/.git/refs/heads/main', "66C9547AA0B1C2D3E4F5A6B7C8D9E0F1A2B3C4D5\n");

        $this->assertSame('66c9547', ReleaseDetector::detect('', $this->base));
    }

    public function test_a_branch_only_in_packed_refs_and_a_detached_head_are_found_too(): void
    {
        file_put_contents($this->base.'/.git/HEAD', "ref: refs/heads/develop\n");
        file_put_contents($this->base.'/.git/packed-refs', "# pack-refs with: peeled\na6b3a38ff0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5 refs/heads/develop\n");
        $this->assertSame('a6b3a38', ReleaseDetector::detect(null, $this->base));

        file_put_contents($this->base.'/.git/HEAD', "4db4dbeff0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5\n");
        $this->assertSame('4db4dbe', ReleaseDetector::detect(null, $this->base));
    }

    public function test_a_monorepo_project_takes_the_version_of_composers_root_package(): void
    {
        file_put_contents($this->base.'/composer.json', '{"name": "projects/furnatura"}');
        file_put_contents($this->base.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->base.'/.git/refs/heads/main', "66c9547aa0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5\n");

        $this->assertSame('1.2.34', ReleaseDetector::detect(null, $this->base, ['pretty_version' => '1.2.34', 'reference' => null]));
        $this->assertSame('v2.0.1', ReleaseDetector::detect(null, $this->base, ['pretty_version' => 'v2.0.1', 'reference' => 'abc1234def']));
    }

    public function test_a_root_package_on_a_branch_gives_way_to_git_and_then_to_the_installed_commit(): void
    {
        $root = ['pretty_version' => 'dev-main', 'reference' => '4FDC32B9a0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5'];
        file_put_contents($this->base.'/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->base.'/.git/refs/heads/main', "66c9547aa0b1c2d3e4f5a6b7c8d9e0f1a2b3c4d5\n");

        $this->assertSame('66c9547', ReleaseDetector::detect(null, $this->base, $root));

        // An image built without .git: the commit Composer installed from.
        (new Filesystem)->deleteDirectory($this->base.'/.git');
        $this->assertSame('4fdc32b', ReleaseDetector::detect(null, $this->base, $root));
        $this->assertSame('4fdc32b', ReleaseDetector::detect(null, $this->base, ['pretty_version' => '1.x-dev', 'reference' => '4fdc32b9a0']));
    }

    public function test_without_any_source_the_release_is_null(): void
    {
        (new Filesystem)->deleteDirectory($this->base.'/.git');

        $this->assertNull(ReleaseDetector::detect(null, $this->base, []));
        $this->assertNull(ReleaseDetector::detect(null, $this->base, ['pretty_version' => '1.0.0+no-version-set', 'reference' => null]));
    }
}
