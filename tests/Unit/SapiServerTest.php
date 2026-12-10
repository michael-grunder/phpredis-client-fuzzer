<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Tests\Unit;

use Mgrunder\RedisClientTester\Harness\CoreBacktrace;
use Mgrunder\RedisClientTester\Harness\CorePattern;
use Mgrunder\RedisClientTester\Harness\FailureClassifier;
use Mgrunder\RedisClientTester\Harness\Fs;
use Mgrunder\RedisClientTester\Sapi\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class SapiServerTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        try {
            Server::assertSupported();
        } catch (\RuntimeException $error) {
            self::markTestSkipped($error->getMessage());
        }
        $this->directory = sys_get_temp_dir() . '/sapi-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700);
    }

    protected function tearDown(): void
    {
        if ($this->directory !== '') {
            Fs::removeTree($this->directory);
        }
    }

    /** @return iterable<string, array{?int}> */
    public static function coreExits(): iterable
    {
        yield 'crashing signal' => [11];
        yield 'reaped before polling' => [null];
    }

    #[DataProvider('coreExits')]
    public function testCoreCollectionIsolatesPidAndPreservesOriginals(?int $signal): void
    {
        $source = $this->directory . '/source';
        mkdir($source);
        $server = new Server($this->directory, 2, 1, 0, 1,
            corePattern: new CorePattern($source . '/core.%e.%p.%t', false));
        (new \ReflectionProperty($server, 'startedAt'))->setValue($server, time() - 1);
        file_put_contents($source . '/core.php.123.1', 'our dump');
        file_put_contents($source . '/core.php.1234.1', 'another run');
        file_put_contents($source . '/core.php.123.2', 'old owner of PID');
        touch($source . '/core.php.123.2', time() - 60);
        symlink($source . '/core.php.1234.1', $source . '/core.php.123.3');
        (new \ReflectionMethod($server, 'observe'))->invoke($server, 123,
            $signal === null ? 'missing' : 'exited', null, $signal, null, null, 'fixture');
        $destination = $this->directory . '/cores/123/core.php.123.1';
        self::assertSame('our dump', file_get_contents($destination));
        self::assertSame([$destination], $server->report()['cores']);
        self::assertSame([$destination], glob($this->directory . '/cores/123/core.*'));
        self::assertFileExists(CoreBacktrace::path($destination));
        (new \ReflectionMethod($server, 'stop'))->invoke($server);
        self::assertStringContainsString('[gdb:', (string) file_get_contents(CoreBacktrace::path($destination)));
        self::assertSame('our dump', file_get_contents($source . '/core.php.123.1'));
        self::assertSame('another run', file_get_contents($source . '/core.php.1234.1'));
        self::assertSame('old owner of PID', file_get_contents($source . '/core.php.123.2'));
        self::assertStringContainsString('core_collected', (string) file_get_contents($this->directory . '/processes.jsonl'));
        file_put_contents($destination, 'retained evidence');
        (new \ReflectionMethod($server, 'collectCores'))->invoke($server, 123);
        self::assertSame('retained evidence', file_get_contents($destination));
        self::assertSame('our dump', file_get_contents($source . '/core.php.123.1'));
        self::assertStringContainsString('core_collection_failed', (string) file_get_contents($this->directory . '/processes.jsonl'));
    }

    public function testCoreCollectionRejectsPatternsWithoutPid(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('core_pattern must contain %p');
        new Server($this->directory, 2, 1, 0, 1, corePattern: new CorePattern('/tmp/core.%e', false));
    }

    public function testConcurrentRequestsReuseWorkersAndHonorStartupArguments(): void
    {
        self::assertSame(0, $this->runFixture('normal'));
        $lines = file($this->directory . '/events.jsonl', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        self::assertCount(16, $lines);
        $active = 0;
        $maximum = 0;
        $pids = [];
        foreach ($lines as $line) {
            $event = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($event);
            self::assertIsInt($event[1]);
            $active += $event[0] === 'start' ? 1 : -1;
            $maximum = max($maximum, $active);
            $pids[$event[1]] = true;
        }
        self::assertSame(2, $maximum);
        self::assertLessThanOrEqual(3, count($pids));
        self::assertGreaterThan(1, count($pids));
        for ($index = 0; $index < 8; $index++) {
            $response = file_get_contents($this->directory . "/request-{$index}.php.http");
            self::assertIsString($response);
            self::assertStringContainsString('cli-server:12', $response);
            self::assertStringContainsString('X-Fuzzer-Pid:', $response);
        }
        $this->assertStopped();
    }

    #[RunInSeparateProcess]
    public function testEmptyProcStatDoesNotKeepAReapedWorkerAlive(): void
    {
        require dirname(__DIR__) . '/Fixtures/sapi-empty-stat.php';
        $server = new Server($this->directory, 2, 1, 0, 1);
        $pids = new \ReflectionProperty($server, 'pids');
        $alive = new \ReflectionMethod($server, 'hasLiveWorkers');
        $pids->setValue($server, [getmypid() => true]);
        self::assertTrue($alive->invoke($server));
        $pids->setValue($server, [-1 => true]);
        self::assertFalse($alive->invoke($server));
    }

    /** @return iterable<string, array{bool, bool, int}> */
    public static function burstRetention(): iterable
    {
        yield 'successful standalone' => [false, false, 0];
        yield 'explicit keep-work' => [true, false, 0];
        yield 'harness owns retention' => [false, true, 0];
        yield 'failure retains evidence' => [false, false, 1];
    }

    #[DataProvider('burstRetention')]
    public function testBurstCleanupHonorsOutcomeAndOwnership(bool $keep, bool $harness, int $exit): void
    {
        $autoload = $this->directory . '/autoload.php';
        file_put_contents($autoload, '<?php namespace Mgrunder\\RedisClientTester\\Cli;'
            . 'class Application { public function __construct($output, $error) {}'
            . ' public function run(array $arguments): int { echo "fixture"; return ' . $exit . '; }}');
        $env = getenv();
        unset($env['REDIS_CLIENT_TESTER_WORK_DIR']);
        if ($harness) {
            $env['REDIS_CLIENT_TESTER_WORK_DIR'] = $this->directory;
        }
        $directory = $this->directory . ($harness ? '/sapi' : '/standalone');
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Fixtures/sapi-burst.php', $autoload,
            ...($harness ? [] : ['--directory=' . $directory]), ...($keep ? ['--keep-work'] : []),
            '--workers=2', '--requests=2', '--idle-ms=0', '--', '--seed=42', '--steps=1'], [
                1 => ['file', $this->directory . '/burst.out', 'w'],
                2 => ['file', $this->directory . '/burst.err', 'w'],
            ], $pipes, null, $env);
        self::assertIsResource($process);
        self::assertSame($exit, proc_close($process));
        if ($keep || $harness || $exit !== 0) {
            self::assertFileExists($directory . '/workload.json');
            self::assertNotEmpty(glob($directory . '/request-*.php'));
        } else {
            self::assertDirectoryDoesNotExist($directory);
        }
    }

    public function testSeededScriptsAreStableAndStartupErrorsPropagateWithoutRedis(): void
    {
        foreach (['first', 'second'] as $name) {
            $process = proc_open([
                PHP_BINARY, dirname(__DIR__, 2) . '/bin/sapi',
                '--directory=' . $this->directory . '/' . $name,
                '--requests=3', '--workers=2', '--idle-ms=0', '--',
                '--seed=42', '--client=invalid-client', '--commands=get,set', '--weight=get:2',
            ], [
                1 => ['file', $this->directory . '/' . $name . '.out', 'w'],
                2 => ['file', $this->directory . '/' . $name . '.err', 'w'],
            ], $pipes);
            self::assertIsResource($process);
            self::assertSame(78, proc_close($process));
        }
        $paths = glob($this->directory . '/first/request-*.php');
        self::assertIsArray($paths);
        self::assertCount(3, $paths);
        foreach ($paths as $path) {
            $source = file_get_contents($path);
            self::assertIsString($source);
            self::assertStringContainsString('--persistent', $source);
            self::assertSame($source, file_get_contents($this->directory . '/second/' . basename($path)));
        }
        self::assertStringContainsString('invalid-client', (string) file_get_contents($this->directory . '/first.err'));
    }

    public function testStepJitterPreservesSeedsAndScalesBudgetsDuringReduction(): void
    {
        $runs = [
            'plain' => [null, 1000], 'zero' => [0, 1000],
            'jitter' => [90, 1000], 'repeat' => [90, 1000], 'reduced' => [90, 100],
            'rounded' => [90, 3], 'single' => [100, 1], 'unlimited' => [0, 0], 'huge' => [90, PHP_INT_MAX],
        ];
        $budgets = array_fill_keys(array_keys($runs), []);
        $seeds = array_fill_keys(array_keys($runs), []);
        foreach ($runs as $name => [$jitter, $steps]) {
            self::assertSame(78, $this->runApplication($name, [
                ...($jitter === null ? [] : ['--step-jitter=' . $jitter]),
                '--', '--steps=' . $steps, '--seconds=1', '--seed=42', '--client=invalid-client',
            ]));
            $manifest = json_decode((string) file_get_contents($this->directory . '/' . $name . '/workload.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($manifest);
            self::assertSame($jitter ?? 0, $manifest['step_jitter']);
            self::assertIsArray($manifest['request_steps']);
            self::assertIsArray($manifest['request_seeds']);
            $seeds[$name] = $manifest['request_seeds'];
            self::assertCount(20, $manifest['request_steps']);
            foreach ($manifest['request_steps'] as $index => $budget) {
                self::assertIsInt($index);
                self::assertIsInt($budget);
                $budgets[$name][] = $budget;
                self::assertGreaterThanOrEqual($steps === 0 ? 0 : 1, $budget);
                self::assertLessThanOrEqual($steps, $budget);
                if ($jitter !== null && $jitter > 0) {
                    self::assertIsInt($seeds[$name][$index]);
                    $script = sprintf('%s/%s/request-%05d-seed-%d.php', $this->directory, $name, $index + 1, $seeds[$name][$index]);
                    self::assertStringContainsString("'--steps={$budget}'", (string) file_get_contents($script));
                }
            }
            self::assertSame($seeds['plain'], $seeds[$name]);
        }
        self::assertSame(array_fill(0, 20, 1000), $budgets['plain']);
        self::assertSame($budgets['plain'], $budgets['zero']);
        self::assertSame($budgets['jitter'], $budgets['repeat']);
        self::assertGreaterThan(1, count(array_unique($budgets['jitter'])));
        self::assertSame(array_fill(0, 20, 1), $budgets['single']);
        self::assertSame(array_fill(0, 20, 0), $budgets['unlimited']);
        foreach ($budgets['jitter'] as $index => $budget) {
            self::assertGreaterThanOrEqual(100, $budget);
            self::assertSame($budget, $budgets['reduced'][$index] * 10);
            self::assertSame(max(1, (int) ceil($budget * 3 / 1000)), $budgets['rounded'][$index]);
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function invalidJitter(): iterable
    {
        foreach (['-1', '101', 'NaN', '1.5'] as $value) {
            yield $value => [['--step-jitter=' . $value, '--', '--seed=42']];
        }
        yield 'unlimited steps' => [['--step-jitter=90', '--', '--steps=0', '--seconds=1', '--seed=42']];
    }

    /** @param list<string> $arguments */
    #[DataProvider('invalidJitter')]
    public function testInvalidJitterIsRejectedBeforeGeneratingScripts(array $arguments): void
    {
        self::assertSame(78, $this->runApplication('invalid', $arguments));
        self::assertDirectoryDoesNotExist($this->directory . '/invalid');
        self::assertStringContainsString('--step-jitter', (string) file_get_contents($this->directory . '/invalid.err'));
    }

    public function testInvalidThreadCountIsRejectedBeforeGeneratingScripts(): void
    {
        self::assertSame(78, $this->runApplication('threads', ['--threads=1', '--']));
        self::assertDirectoryDoesNotExist($this->directory . '/threads');
    }

    public function testThreadedPoolRejectsWorkerHealing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('--heal cannot fork a threaded PHP server');
        new Server($this->directory, 2, 1, 0, 1, stopOnWorkerExit: false,
            heal: true, threads: 2);
    }

    public function testNtsServerFailsThreadedReadinessBeforeWorkload(): void
    {
        if (PHP_ZTS) {
            self::markTestSkipped('Requires an NTS CLI executable');
        }
        self::assertSame(1, $this->runApplication('nts', [
            '--threads=2', '--requests=1', '--', '--seed=42', '--client=invalid-client',
        ]));
        self::assertStringContainsString('--threads requires a ZTS CLI server',
            (string) file_get_contents($this->directory . '/nts/server.stderr.log'));
        self::assertSame([], glob($this->directory . '/nts/request-*.http'));
    }

    /** @param list<string> $arguments */
    private function runApplication(string $name, array $arguments): int
    {
        $process = proc_open([
            PHP_BINARY, dirname(__DIR__, 2) . '/bin/sapi',
            '--directory=' . $this->directory . '/' . $name,
            '--workers=2', '--idle-ms=0', ...$arguments,
        ], [
            1 => ['file', $this->directory . '/' . $name . '.out', 'w'],
            2 => ['file', $this->directory . '/' . $name . '.err', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        return proc_close($process);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function failures(): iterable
    {
        yield 'timeout' => ['timeout', 124, 'timeout'];
        yield 'worker signal' => ['crash', 139, 'crash'];
        yield 'PHP fatal' => ['fatal', 1, 'failure'];
        yield 'configuration error' => ['startup', 78, 'startup'];
        yield 'Valgrind worker errors' => ['valgrind', 1, 'failure'];
        yield 'fatal after HTTP success' => ['shutdown-fatal', 1, 'failure'];
    }

    #[DataProvider('failures')]
    public function testFailuresAreNotSuccessfulHttpResponses(string $mode, int $exit, string $kind): void
    {
        self::assertSame($exit, $this->runFixture($mode));
        self::assertSame($kind, FailureClassifier::fromExit(false, null, $exit)->kind());
        self::assertFileExists($this->directory . '/request-0.php.http');
        self::assertFileExists($this->directory . '/server.stderr.log');
        $this->assertStopped();
    }

    private function runFixture(string $mode): int
    {
        return proc_close($this->launchFixture($mode));
    }

    /** @return resource */
    private function launchFixture(string $mode)
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Fixtures/sapi-server.php', $this->directory, $mode], [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $this->directory . '/stdout.log', 'w'],
            2 => ['file', $this->directory . '/stderr.log', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        return $process;
    }

    public function testIdleWorkerDeathIsDetectedWithoutAnotherRequest(): void
    {
        $process = $this->launchFixture('idle');
        try {
            $this->waitForIdle();
            $pids = file($this->directory . '/pids.txt', FILE_IGNORE_NEW_LINES);
            self::assertIsArray($pids);
            self::assertGreaterThanOrEqual(3, count($pids));
            self::assertTrue(posix_kill((int) $pids[1], SIGKILL));
            self::assertSame(137, proc_close($process));
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        $this->assertStopped();
    }

    public function testSupervisorTerminationLetsTheServerExitNormally(): void
    {
        $process = $this->launchFixture('idle');
        try {
            $this->waitForIdle();
            self::assertTrue(proc_terminate($process, SIGTERM));
            self::assertSame(128 + SIGTERM, proc_close($process));
        } finally {
            Server::stopOrphans($this->directory);
            if (is_resource($process)) {
                proc_terminate($process, SIGKILL);
                proc_close($process);
            }
        }
        $lines = file($this->directory . '/processes.jsonl', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        $parentExit = null;
        foreach ($lines as $line) {
            $event = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($event);
            if (($event['role'] ?? null) === 'parent' && ($event['state'] ?? null) === 'exited') {
                $parentExit = $event;
            }
        }
        self::assertIsArray($parentExit);
        self::assertSame(0, $parentExit['exit_code']);
        self::assertNull($parentExit['signal']);
        $this->assertStopped();
    }

    public function testHarnessCanCleanUpAfterSupervisorIsKilled(): void
    {
        $process = $this->launchFixture('idle');
        try {
            $this->waitForIdle();
            proc_terminate($process, SIGKILL);
            proc_close($process);
        } finally {
            Server::stopOrphans($this->directory);
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        $this->assertStopped();
    }

    public function testCleanupFindsWorkersEvenWhenOnlyTheDeadParentWasRecorded(): void
    {
        $process = $this->launchFixture('idle');
        $pids = false;
        try {
            $this->waitForIdle();
            $pids = file_get_contents($this->directory . '/pids.txt');
            self::assertIsString($pids);
            $parent = (int) strtok($pids, "\n");
            proc_terminate($process, SIGKILL);
            proc_close($process);
            posix_kill($parent, SIGKILL);
            file_put_contents($this->directory . '/pids.txt', $parent . "\n");
            Server::stopOrphans($this->directory, true);
            file_put_contents($this->directory . '/pids.txt', $pids);
            $this->assertStopped();
        } finally {
            if (is_string($pids)) {
                file_put_contents($this->directory . '/pids.txt', $pids);
            }
            Server::stopOrphans($this->directory);
            if (is_resource($process)) {
                proc_terminate($process, SIGKILL);
                proc_close($process);
            }
        }
    }

    private function waitForIdle(): void
    {
        $deadline = microtime(true) + 5.0;
        do {
            $response = @file_get_contents($this->directory . '/request-0.php.http');
            if ($response !== false && str_ends_with($response, 'idle')) {
                return;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        self::fail('fixture did not reach its idle interval');
    }

    private function assertStopped(): void
    {
        $pids = file($this->directory . '/pids.txt', FILE_IGNORE_NEW_LINES);
        self::assertIsArray($pids);
        foreach ($pids as $pid) {
            $deadline = microtime(true) + 2;
            do {
                $stat = @file_get_contents('/proc/' . $pid . '/stat');
                if ($stat === false || str_contains($stat, ') Z ')) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            if ($stat !== false) {
                self::assertStringContainsString(') Z ', $stat, 'server process still alive: ' . $pid);
            }
        }
    }
}
