<?php

namespace Klaxon\Laravel\Tests;

use ErrorException;
use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collectors\MemoryCollector;
use Klaxon\Laravel\Report\Collectors\OsCollector;
use Klaxon\Laravel\Report\Collectors\ResourcesCollector;
use Klaxon\Laravel\Tests\Concerns\BuildsReports;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * System values of the status report (ZADANI-STAV 3 "Prostředky", 3.4, 3.5): the system from os-release, memory from
 * /proc/meminfo with a lower cgroup v1/v2 limit in a container, CPUs - read from a directory standing in for the
 * Linux root, so it runs on any system. What cannot be read (Windows, open_basedir) is null, never an exception,
 * and nothing is run as a process.
 */
class ReportSystemTest extends TestCase
{
    use BuildsReports;

    private const GIB = 1024 * 1024 * 1024;

    private const MEMINFO = "MemTotal:        8000000 kB\nMemFree:          500000 kB\nMemAvailable:    6000000 kB\nBuffers:          100000 kB\nCached:          2000000 kB\nHugePages_Total:       0\n";

    public function test_the_system_comes_from_os_release(): void
    {
        $root = $this->systemRoot(['etc/os-release' => implode("\n", [
            'PRETTY_NAME="Debian GNU/Linux 12 (bookworm)"',
            'NAME="Debian GNU/Linux"',
            'VERSION_ID="12"',
            'VERSION="12 (bookworm)"',
            'ID=debian',
            '# a comment',
            'HOME_URL="https://www.debian.org/"',
        ])]);

        $os = (new OsCollector($root))->collect($this->backends());

        $this->assertSame('debian', $os['id']);
        $this->assertSame('12', $os['version']);
        $this->assertSame('Debian GNU/Linux 12 (bookworm)', $os['name']);
        $this->assertSame(PHP_OS_FAMILY, $os['family']);
        $this->assertSame(php_uname('r'), $os['kernel']);
        $this->assertSame(php_uname('m'), $os['arch']);
    }

    public function test_alpine_has_its_os_release_in_usr_lib(): void
    {
        $root = $this->systemRoot(['usr/lib/os-release' => "NAME=\"Alpine Linux\"\nID=alpine\nVERSION_ID=3.20.3\nPRETTY_NAME=\"Alpine Linux v3.20\"\n"]);

        $os = (new OsCollector($root))->collect($this->backends());

        $this->assertSame(['alpine', '3.20.3', 'Alpine Linux v3.20'], [$os['id'], $os['version'], $os['name']]);
    }

    public function test_memory_comes_from_meminfo(): void
    {
        $root = $this->systemRoot(['proc/meminfo' => self::MEMINFO]);

        $this->assertSame(
            ['total_bytes' => 8000000 * 1024, 'available_bytes' => 6000000 * 1024],
            (new MemoryCollector($root))->collect($this->backends()),
        );
    }

    public function test_kernels_without_mem_available_count_free_buffers_and_cache(): void
    {
        $root = $this->systemRoot(['proc/meminfo' => "MemTotal: 8000000 kB\nMemFree: 500000 kB\nBuffers: 100000 kB\nCached: 2000000 kB\n"]);

        $this->assertSame(2600000 * 1024, (new MemoryCollector($root))->collect($this->backends())['available_bytes']);
    }

    public function test_a_lower_cgroup_v2_limit_is_the_memory_of_the_container(): void
    {
        $root = $this->systemRoot([
            'proc/meminfo' => self::MEMINFO,
            'proc/self/cgroup' => "0::/\n",
            'sys/fs/cgroup/memory.max' => (string) self::GIB."\n",
            'sys/fs/cgroup/memory.current' => (string) (700 * 1024 * 1024)."\n",
            'sys/fs/cgroup/memory.stat' => "anon 400000000\nfile 300000000\ninactive_file ".(200 * 1024 * 1024)."\nactive_file 1000\n",
        ]);

        // Available = limit - (usage - inactive file cache), as docker stats counts it.
        $this->assertSame(
            ['total_bytes' => self::GIB, 'available_bytes' => self::GIB - 500 * 1024 * 1024],
            (new MemoryCollector($root))->collect($this->backends()),
        );
    }

    public function test_the_cgroup_of_the_process_is_found_without_a_private_cgroup_namespace(): void
    {
        $root = $this->systemRoot([
            'proc/meminfo' => self::MEMINFO,
            'proc/self/cgroup' => "0::/system.slice/docker-abc.scope\n",
            'sys/fs/cgroup/system.slice/docker-abc.scope/memory.max' => (string) (2 * self::GIB),
            'sys/fs/cgroup/system.slice/docker-abc.scope/memory.current' => (string) self::GIB,
        ]);

        $this->assertSame(['total_bytes' => 2 * self::GIB, 'available_bytes' => self::GIB], (new MemoryCollector($root))->collect($this->backends()));
    }

    public function test_a_cgroup_v1_limit_is_used_too(): void
    {
        $root = $this->systemRoot([
            'proc/meminfo' => self::MEMINFO,
            'proc/self/cgroup' => "12:memory:/docker/abc\n11:cpu,cpuacct:/docker/abc\n",
            'sys/fs/cgroup/memory/docker/abc/memory.limit_in_bytes' => (string) self::GIB,
            'sys/fs/cgroup/memory/docker/abc/memory.usage_in_bytes' => (string) (600 * 1024 * 1024),
            'sys/fs/cgroup/memory/docker/abc/memory.stat' => "cache 1\ntotal_inactive_file ".(100 * 1024 * 1024)."\n",
        ]);

        $this->assertSame(
            ['total_bytes' => self::GIB, 'available_bytes' => self::GIB - 500 * 1024 * 1024],
            (new MemoryCollector($root))->collect($this->backends()),
        );
    }

    public function test_a_container_without_a_limit_keeps_the_memory_of_the_host(): void
    {
        $expected = ['total_bytes' => 8000000 * 1024, 'available_bytes' => 6000000 * 1024];

        $v2 = $this->systemRoot(['proc/meminfo' => self::MEMINFO, 'proc/self/cgroup' => "0::/\n", 'sys/fs/cgroup/memory.max' => "max\n"]);
        $v1 = $this->systemRoot([
            'proc/meminfo' => self::MEMINFO,
            'proc/self/cgroup' => "4:memory:/\n",
            'sys/fs/cgroup/memory/memory.limit_in_bytes' => '9223372036854771712',
        ]);
        // A limit above the host memory changes nothing either.
        $higher = $this->systemRoot(['proc/meminfo' => self::MEMINFO, 'sys/fs/cgroup/memory.max' => (string) (64 * self::GIB)]);

        $this->assertSame($expected, (new MemoryCollector($v2))->collect($this->backends()));
        $this->assertSame($expected, (new MemoryCollector($v1))->collect($this->backends()));
        $this->assertSame($expected, (new MemoryCollector($higher))->collect($this->backends()));
    }

    public function test_cpus_come_from_cpuinfo(): void
    {
        $root = $this->systemRoot(['proc/cpuinfo' => "processor\t: 0\nmodel name\t: x\n\nprocessor\t: 1\nmodel name\t: x\n\nprocessor\t: 2\n"]);

        $this->assertSame(3, (new ResourcesCollector($this->app, $root))->collect($this->backends())['cpus']);
    }

    public function test_without_the_system_files_the_values_are_null(): void
    {
        $empty = $this->systemRoot([]);

        $this->assertNull((new MemoryCollector($empty))->collect($this->backends()));
        $os = (new OsCollector($empty))->collect($this->backends());
        $this->assertSame([null, null, null], [$os['id'], $os['version'], $os['name']]);
    }

    public function test_garbage_in_the_system_files_is_ignored(): void
    {
        $root = $this->systemRoot([
            'proc/meminfo' => "MemTotal: lots\n\0\0binary",
            'proc/self/cgroup' => "garbage\n",
            'sys/fs/cgroup/memory.max' => "-5\n",
        ]);

        $this->assertNull((new MemoryCollector($root))->collect($this->backends()));
    }

    public function test_storage_logs_counts_only_files_directly_in_the_directory(): void
    {
        $storage = $this->systemRoot([
            'logs/laravel.log' => str_repeat('x', 1000),
            'logs/laravel-2026-12-15.log' => str_repeat('x', 500),
            'logs/archive/old.log' => str_repeat('x', 10000),
        ]);
        $this->app->useStoragePath($storage);

        $this->assertSame(1500, (new ResourcesCollector($this->app))->collect($this->backends())['logs_bytes']);
    }

    /**
     * open_basedir blocks /proc, /sys and /etc: every read warns - Laravel would turn that into an ErrorException.
     * The report still goes out, with null where the system could not be read. In its own process, because
     * open_basedir cannot be relaxed again.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_open_basedir_leaves_values_out_without_an_exception(): void
    {
        $this->enableReport();
        ini_set('open_basedir', implode(PATH_SEPARATOR, [dirname(__DIR__), sys_get_temp_dir()]));

        try {
            file_get_contents('/etc/os-release');
            $this->fail('Outside open_basedir the read should have warned.');
        } catch (ErrorException $warning) {
            $this->assertStringContainsString('open_basedir', $warning->getMessage());
        }

        $report = $this->buildReport();

        $this->assertNull($report['runtime']['os']['id']);
        $this->assertArrayNotHasKey('memory', $report['resources']);
        $this->assertSame(PHP_VERSION, $report['runtime']['php']);
        $this->assertSame('ok', $report['checks']['storage']['status']);
        $this->assertNotEmpty($report['packages']);
    }

    public function test_the_library_never_starts_a_process(): void
    {
        $forbidden = ['exec', 'shell_exec', 'proc_open', 'popen', 'passthru', 'system', 'pcntl_exec'];
        $found = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__).'/src')) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            // Code tokens only - comments and strings may mention anything.
            $tokens = array_values(array_filter(
                token_get_all((string) file_get_contents($file->getPathname())),
                fn ($token) => ! is_array($token) || ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
            ));

            foreach ($tokens as $i => $token) {
                $previous = $tokens[$i - 1] ?? null;
                $isCall = is_array($token) && in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                    && in_array(strtolower(ltrim($token[1], '\\')), $forbidden, true)
                    && ($tokens[$i + 1] ?? null) === '('
                    && ! (is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true));

                if ($isCall || $token === '`') {
                    $found[] = $file->getFilename().': '.(is_array($token) ? $token[1] : $token);
                }
            }
        }

        $this->assertSame([], $found);
    }

    private function backends(): Backends
    {
        return new Backends($this->app, microtime(true) + 5);
    }
}
