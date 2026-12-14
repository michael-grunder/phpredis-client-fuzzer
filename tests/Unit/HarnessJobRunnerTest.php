<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Tests\Unit;

use Mgrunder\RedisClientTester\Harness\CommandTemplate;
use Mgrunder\RedisClientTester\Harness\CorePattern;
use Mgrunder\RedisClientTester\Harness\Fs;
use Mgrunder\RedisClientTester\Harness\HarnessOptions;
use Mgrunder\RedisClientTester\Harness\Job;
use Mgrunder\RedisClientTester\Harness\JobRunner;
use Mgrunder\RedisClientTester\Harness\JobStatus;
use Mgrunder\RedisClientTester\Harness\ReproStore;
use Mgrunder\RedisClientTester\Harness\Reducer;
use Mgrunder\RedisClientTester\Harness\RunLog;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Runs real child processes (plain PHP one-liners and a shell stand-in for
 * `rr record`); no Redis server is involved.
 */
final class HarnessJobRunnerTest extends TestCase
{
    private string $root = '';

    public function testEachRunOwnsItsReadyProxyPortAndReleasesItsChild(): void
    {
        if (!function_exists('posix_kill')) {
            self::markTestSkipped('checking foreground proxy PIDs requires posix');
        }
        $root = $this->workspace();
        $proxy = $root . '/evilresp';
        file_put_contents($proxy, <<<'SH'
#!/bin/sh
[ "$*" = "--proxy localhost:8000 --auto-port --ready-json" ] || exit 1
port=$((20000 + $$ % 30000))
echo "$$" >&2
printf '{"version":1,"mode":"cluster","seed":"127.0.0.1:%d","seed_port":%d}\n' "$port" "$port"
exec sleep 60
SH);
        chmod($proxy, 0755);
        $worker = $root . '/port.php';
        file_put_contents($worker, '<?php echo $argv[1];');
        $runner = $this->runner($root, [
            '--evilresp-upstream=localhost:8000', '--evilresp-binary=' . $proxy,
            '--keep-work',
        ], [$worker, '{port}']);

        try {
            $first = $runner->spawn(0, null, 41);
            $second = $runner->spawn(1, null, 42);
            self::assertNotSame($first->port, $second->port);
            $firstPid = (int) file_get_contents($first->workDir . '/evilresp.log');
            $secondPid = (int) file_get_contents($second->workDir . '/evilresp.log');
            $this->await($runner, $first);
            self::assertFalse(posix_kill($firstPid, 0));
            self::assertTrue(posix_kill($secondPid, 0));
            self::assertSame((string) $first->port, file_get_contents($first->workDir . '/stdout.log'));

            $trial = $runner->rerun($first->seed, $first->port, 1, 3, false);
            $ready = json_decode((string) file_get_contents($trial->workDir . '/evilresp-ready.json'), true);
            self::assertIsArray($ready);
            self::assertSame($ready['seed_port'], (int) file_get_contents($trial->workDir . '/stdout.log'));
            self::assertNotSame($firstPid, (int) file_get_contents($trial->workDir . '/evilresp.log'));
            $runner->cleanup();
            self::assertFalse(posix_kill($secondPid, 0));
        } finally {
            $runner->cleanup();
        }
    }

    public function testStandaloneReadinessStopsProxyBeforeWorkerLaunch(): void
    {
        if (!function_exists('posix_kill')) {
            self::markTestSkipped('checking foreground proxy PIDs requires posix');
        }
        $root = $this->workspace();
        $proxy = $root . '/evilresp';
        file_put_contents($proxy, <<<'SH'
#!/bin/sh
echo "$$" >&2
echo '{"version":1,"mode":"standalone","seed":"127.0.0.1:8000","seed_port":8000}'
exec sleep 60
SH);
        chmod($proxy, 0755);
        $runner = $this->runner($root, [
            '--evilresp-upstream=localhost:8000', '--evilresp-binary=' . $proxy,
        ], [...$this->child(0), '{port}']);
        try {
            $runner->spawn(0, null, 41);
            self::fail('a standalone proxy must not start a cluster worker');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('did not discover a cluster', $error->getMessage());
            $dir = $root . '/work/run-00001';
            self::assertFileDoesNotExist($dir . '/stdout.log');
            self::assertFalse(posix_kill((int) file_get_contents($dir . '/evilresp.log'), 0));
        } finally {
            $runner->cleanup();
        }
    }

    public function testCompatibilityLaunchesCoordinatorAndPreservesArtifacts(): void
    {
        $root = $this->workspace();
        $script = $root . '/compatibility';
        file_put_contents($script, <<<'PHP'
<?php
$dir = getenv('REDIS_CLIENT_TESTER_WORK_DIR') . '/compatibility';
mkdir($dir);
file_put_contents($dir . '/evidence.txt', 'both outcomes');
echo json_encode($argv);
exit(2);
PHP);
        $runner = $this->runner($root, ['--capture=compatibility', '--php-args=-n -d a=1',
            '--php-args2=-n -d a=2', '--php-ini2=second.ini'], [$script]);
        $job = $this->await($runner, $runner->spawn(0, null, 42));
        self::assertSame(JobStatus::Failed, $job->status);
        self::assertNotNull($job->reproDir);
        self::assertSame('compatibility', $this->meta($job->reproDir)['kind']);
        self::assertStringContainsString('/compatibility/', $job->reproDir);
        self::assertFileExists($job->reproDir . '/compatibility/evidence.txt');
        self::assertSame(PHP_BINARY, $job->argv[0]);
        self::assertSame($script, $job->argv[1]);
        self::assertContains("--php-args='a=1'", $job->argv);
        self::assertContains("--php-args2='a=2'", $job->argv);
        self::assertContains('--php-ini2=second.ini', $job->argv);
    }

    public function testChildTimeoutDoesNotClaimTheHarnessDeadlineExpired(): void
    {
        $root = $this->workspace();
        $runner = $this->runner($root, ['--capture=timeouts', '--run-timeout=600'], $this->child(124));
        $job = $this->await($runner, $runner->spawn(0, null, 42));
        self::assertSame(JobStatus::TimedOut, $job->status);
        self::assertNotNull($job->reproDir);
        $meta = $this->meta($job->reproDir);
        self::assertTrue($meta['timed_out']);
        self::assertNull($meta['run_timeout_seconds']);
        self::assertNull($meta['kill_signal']);
    }

    public function testCleanupKillsDetachedSapiWorkersAndKeepsArtifacts(): void
    {
        $root = $this->workspace();
        $runner = $this->runner($root, [], [
            'php', dirname(__DIR__) . '/Fixtures/sapi-server.php', 'harness', 'idle',
        ]);
        $job = $runner->spawn(0, null, 42);
        try {
            $deadline = microtime(true) + 5;
            do {
                $response = @file_get_contents($job->workDir . '/sapi/request-0.php.http');
                if ($response !== false && str_ends_with($response, 'idle')) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertIsString($response);
            self::assertStringEndsWith('idle', $response);
            $pids = file($job->workDir . '/sapi/pids.txt', FILE_IGNORE_NEW_LINES);
            self::assertIsArray($pids);
            self::assertGreaterThanOrEqual(3, count($pids));
            $runner->cleanup();
            foreach ([$job->pid, ...$pids] as $pid) {
                self::assertTrue($this->waitForExit((int) $pid, 2), 'surviving process: ' . $pid);
            }
            self::assertFileExists($job->workDir . '/sapi/request-0.php.http');
        } finally {
            $runner->cleanup();
            $runner->poll($job, true);
        }
    }

    public function testNormalCompletionKillsChildrenLeftInTheRunGroup(): void
    {
        $root = $this->workspace();
        $script = $root . '/fork.php';
        file_put_contents($script, <<<'PHP'
<?php
$pid = pcntl_fork();
if ($pid === 0) {
    sleep(60);
    exit(0);
}
file_put_contents(__DIR__ . '/child.pid', (string) $pid);
PHP);
        $runner = $this->runner($root, [], ['php', $script], setsid: '/usr/bin/setsid');
        $job = $runner->spawn(0, null, 42);
        try {
            $this->await($runner, $job);
            $pid = (int) file_get_contents($root . '/child.pid');
            self::assertGreaterThan(1, $pid);
            self::assertTrue($this->waitForExit($pid, 2));
        } finally {
            $runner->cleanup();
        }
    }

    public function testServerChildrenReceiveConcreteStartupArgsAndAnIsolatedArtifactDirectory(): void
    {
        $root = $this->workspace();
        $script = $root . '/sapi-child.php';
        file_put_contents($script, <<<'PHP'
<?php
$directory = getenv('REDIS_CLIENT_TESTER_WORK_DIR') . '/sapi';
mkdir($directory);
file_put_contents($directory . '/args.json', getenv('REDIS_CLIENT_TESTER_PHP_ARGS'));
file_put_contents($directory . '/request.php', '<?php echo "preserved";');
exit(1);
PHP);
        $runner = $this->runner($root, ['--capture=failures', '--php-args=-dprecision=12'], ['php', $script]);
        $job = $this->await($runner, $runner->spawn(0, null, 42));
        self::assertSame(JobStatus::Failed, $job->status);
        self::assertNotNull($job->reproDir);
        self::assertSame(['-dprecision=12'], json_decode((string) file_get_contents($job->reproDir . '/sapi/args.json'), true));
        self::assertFileExists($job->reproDir . '/sapi/request.php');
        self::assertStringContainsString('-dprecision=12', (string) file_get_contents($job->reproDir . '/command.txt'));
    }

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            Fs::removeTree($this->root);
        }
    }

    public function testSanitizerCaptureAndReductionKeepReportsEvenWithExitZero(): void
    {
        $root = $this->workspace();
        $runner = $this->runner($root, ['--capture=sanitizers'], [
            'php', \dirname(__DIR__) . '/Fixtures/sanitizer-child.php', '{steps}', '0',
        ], steps: 8);
        $job = $this->await($runner, $runner->spawn(0, null, 42));
        self::assertSame(JobStatus::SanitizerFailed, $job->status);
        self::assertNotNull($job->reproDir);
        self::assertSame($root . '/out/sanitizer', dirname($job->reproDir));
        self::assertSame('sanitizer', $this->meta($job->reproDir)['kind']);
        self::assertStringContainsString('heap-use-after-free', (string) file_get_contents($job->reproDir . '/stderr.log'));
        $reduced = (new Reducer($runner, 10.0))->reduce($job);
        self::assertNotNull($reduced);
        self::assertSame(3, $reduced['steps']);
        self::assertSame('sanitizer', $reduced['outcome']->verdict->kind());
        self::assertNotNull($reduced['outcome']->sanitizer);
    }

    public function testSanitizerReportsRespectExplicitCaptureSelection(): void
    {
        $root = $this->workspace();
        $runner = $this->runner($root, ['--capture=crashes'], [
            'php', \dirname(__DIR__) . '/Fixtures/sanitizer-child.php', '3', '1',
        ]);
        $job = $this->await($runner, $runner->spawn(0, null, 42));
        self::assertSame(JobStatus::Skipped, $job->status);
        self::assertTrue($job->failure);
        self::assertNull($job->reproDir);
    }

    public function testAnUnfinalisedTraceIsParkedUnderFailedInsteadOfBecomingAReproducer(): void
    {
        $root = $this->workspace();
        $runner = $this->runner($root, ['--rr', '--trace-timeout=0.3'], $this->child(0), $this->fakeRr('quiet-abort'));
        $beats = 0;
        $runner->setHeartbeat(static function () use (&$beats): void {
            $beats++;
        });

        $job = $this->await($runner, $runner->spawn(0, null, 7));
        self::assertGreaterThan(1, $beats, 'capture must refresh while waiting for the trace');

        // Nothing in stderr says the recorder was at fault, so this stays a
        // failure — one whose evidence simply cannot be replayed.
        self::assertSame(JobStatus::CaptureFailed, $job->status);
        self::assertNotNull($job->reproDir);
        self::assertSame($root . '/out/' . ReproStore::FAILED, dirname($job->reproDir));
        self::assertFileExists($job->reproDir . '/FAILED.txt');
        self::assertFileExists($job->reproDir . '/rr-trace/incomplete');
        self::assertStringContainsString('never finalised', (string) $job->traceFailure);
        self::assertStringContainsString('incomplete', $job->note);

        $meta = $this->meta($job->reproDir);
        self::assertSame('incomplete', $meta['rr_trace']);
        self::assertIsString($meta['capture_failure']);
        self::assertStringContainsString('never finalised', $meta['capture_failure']);
    }

    public function testRrDyingBeforeItRecordedAnythingIsDiscardedAsRecorderNoise(): void
    {
        $root = $this->workspace();
        $runner = $this->runner($root, ['--rr'], $this->child(0), $this->fakeRr('fatal'));

        $job = $this->await($runner, $runner->spawn(0, null, 7));

        // rr's SIGABRT is not the client's crash, so the run is neither a
        // failure nor a capture: only rr's own diagnostic is kept.
        self::assertSame(JobStatus::RrAborted, $job->status);
        self::assertFalse($job->failure);
        self::assertNull($job->reproDir);
        self::assertStringContainsString('STOP-SIGWINCH', (string) $job->rrFatal);
        self::assertStringContainsString('rr aborted while recording', $job->note);
        self::assertDirectoryDoesNotExist($job->workDir);
        self::assertDirectoryDoesNotExist($root . '/out/' . ReproStore::FAILED);
    }

    public function testRrDyingAfterItFinalisedTheTraceIsAlsoDiscarded(): void
    {
        $root = $this->workspace();
        $runner = $this->runner($root, ['--rr'], $this->child(0), $this->fakeRr('late-fatal'));

        $job = $this->await($runner, $runner->spawn(0, null, 7));

        // The trace is complete, so only rr's own backtrace in stderr says the
        // SIGABRT belongs to the recorder rather than to the client.
        self::assertSame(JobStatus::RrAborted, $job->status);
        self::assertFalse($job->failure);
        self::assertNull($job->reproDir);
        self::assertStringContainsString('backtrace', (string) $job->rrFatal);
        self::assertDirectoryDoesNotExist($root . '/out/' . ReproStore::FAILED);
    }

    public function testKeepWorkPreservesTheArtifactsOfARunRrAbortedOn(): void
    {
        $root = $this->workspace();
        $runner = $this->runner($root, ['--rr', '--keep-work'], $this->child(0), $this->fakeRr('fatal'));

        $job = $this->await($runner, $runner->spawn(0, null, 7));

        self::assertSame(JobStatus::RrAborted, $job->status);
        self::assertFileExists($job->workDir . '/stderr.log');
        self::assertFileExists($job->workDir . '/rr-trace/incomplete');
    }

    /** @return iterable<string, array{bool, int}> */
    public static function uncapturedRecordings(): iterable
    {
        yield 'successful recording' => [false, 0];
        yield 'unselected failure' => [false, 3];
        yield 'explicit keep-work' => [true, 0];
    }

    #[DataProvider('uncapturedRecordings')]
    public function testUncapturedRrWorkIsRemovedUnlessExplicitlyKept(bool $keep, int $exit): void
    {
        $root = $this->workspace();
        $runner = $this->runner($root, ['--rr', '--capture=crashes', ...($keep ? ['--keep-work'] : [])],
            $this->child($exit), $this->fakeRr('ok'));
        $job = $this->await($runner, $runner->spawn(0, null, 42));
        self::assertNull($job->reproDir);
        if ($keep) {
            self::assertDirectoryExists($job->workDir . '/rr-trace');
            self::assertFileExists($job->workDir . '/stdout.log');
        } else {
            self::assertDirectoryDoesNotExist($job->workDir);
        }
    }

    public function testAFinalisedTraceIsCapturedAsAnOrdinaryReproducer(): void
    {
        $root = $this->workspace();
        $runner = $this->runner(
            $root,
            ['--rr', '--capture', 'failures'],
            $this->child(3),
            $this->fakeRr('ok'),
        );

        $job = $this->await($runner, $runner->spawn(0, null, 7));

        self::assertSame(JobStatus::Failed, $job->status);
        self::assertNotNull($job->reproDir);
        self::assertSame($root . '/out/failure', dirname($job->reproDir));
        self::assertDirectoryExists($job->reproDir . '/rr-trace');
        self::assertFileDoesNotExist($job->reproDir . '/rr-trace/incomplete');
        self::assertNull($job->traceFailure);
        self::assertSame('complete', $this->meta($job->reproDir)['rr_trace']);
    }

    /** @return iterable<string, array{bool}> */
    public static function recordingModes(): iterable
    {
        yield 'plain' => [false];
        yield 'rr' => [true];
    }

    #[DataProvider('recordingModes')]
    public function testChildReceivesYamlAndCliEnvironment(bool $record): void
    {
        $root = $this->workspace();
        $config = $root . '/env.yaml';
        file_put_contents($config, "harness:\n  env: ['FIRST=yaml', 'EMPTY=', 'LABEL=base']\n"
            . ($record ? "  rr-env: ['LABEL=recorded']\n" : ''));
        $child = $root . '/env.php';
        file_put_contents($child, '<?php echo json_encode([getenv("FIRST"), getenv("EMPTY"), getenv("LABEL")]);');
        $runner = $this->runner(
            $root,
            ['--config', $config, '--env', 'FIRST=a b,c=d', '--keep-work',
                ...($record ? ['--rr-env=LABEL=override'] : [])],
            [$child],
            $record ? $this->fakeRr('ok') : null,
        );
        $job = $this->await($runner, $runner->spawn(0, null, 42));
        self::assertSame($record ? '["a b,c=d","","override"]' : '["a b,c=d","","base"]',
            file_get_contents($job->workDir . '/stdout.log'));
    }

    public function testShutdownStillCapturesARunThatHadAlreadyFailed(): void
    {
        $root = $this->workspace();
        $runner = $this->runner($root, ['--capture', 'failures'], $this->child(3));

        $job = $runner->spawn(0, null, 7);
        self::assertNotNull($job->pid);
        self::assertTrue($this->waitForExit($job->pid), 'the child did not exit in time');

        $runner->poll($job, true);

        self::assertSame(JobStatus::Failed, $job->status);
        self::assertNotNull($job->reproDir);
        self::assertSame(3, $job->exitCode);
    }

    public function testShutdownDiscardsARunItHadToKill(): void
    {
        $root = $this->workspace();
        $runner = $this->runner($root, ['--capture', 'failures'], $this->child(0, 30.0));

        $job = $runner->spawn(0, null, 7);
        $runner->poll($job, true);

        self::assertSame(JobStatus::Skipped, $job->status);
        self::assertSame('stopped', $job->note);
        self::assertNull($job->reproDir);
    }

    public function testTheRunLogKeepsTheOutputOfARunThatPassedAndWasDiscarded(): void
    {
        $root = $this->workspace();
        $log = new RunLog($root . '/runs.log', 4242);
        $runner = $this->runner($root, [], $this->child(0), null, $log);

        $job = $this->await($runner, $runner->spawn(0, 7000, 7));

        self::assertSame(JobStatus::Passed, $job->status);
        self::assertDirectoryDoesNotExist($job->workDir);

        // The work directory is gone, so this file is the only place the run's
        // output still exists.
        $contents = (string) file_get_contents($log->path());
        self::assertStringContainsString('run=1 seed=7 port=7000', $contents);
        self::assertStringContainsString(':: ok', $contents);
        self::assertStringContainsString('harness-child exiting with 0', $contents);
    }

    public function testTheRunLogLabelsAFailureAndStillCapturesItAsAReproducer(): void
    {
        $root = $this->workspace();
        $log = new RunLog($root . '/runs.log', 4242);
        $runner = $this->runner($root, ['--capture', 'failures'], $this->child(3), null, $log);

        $job = $this->await($runner, $runner->spawn(0, null, 7));

        self::assertSame(JobStatus::Failed, $job->status);
        self::assertNotNull($job->reproDir);
        self::assertFileExists($job->reproDir . '/stdout.log');

        $contents = (string) file_get_contents($log->path());
        self::assertStringContainsString(':: exit 3', $contents);
        self::assertStringContainsString('harness-child exiting with 3', $contents);
    }

    public function testTheRunLogRecordsWhatARunKilledAtShutdownHadPrinted(): void
    {
        $root = $this->workspace();
        $log = new RunLog($root . '/runs.log', 4242);
        $runner = $this->runner($root, [], $this->child(0, 30.0), null, $log);

        $job = $runner->spawn(0, null, 7);
        self::assertTrue($this->waitForOutput($job), 'the child never printed anything');
        $runner->poll($job, true);

        self::assertSame(JobStatus::Skipped, $job->status);

        // The run never finished, but whatever it had already printed is kept.
        $contents = (string) file_get_contents($log->path());
        self::assertStringContainsString(':: stopped', $contents);
        self::assertStringContainsString('harness-child exiting with 0', $contents);
    }

    public function testReductionRerunsAreNotLogged(): void
    {
        $root = $this->workspace();
        $log = new RunLog($root . '/runs.log', 4242);
        $runner = $this->runner($root, ['--capture', 'failures'], $this->child(3), null, $log);

        $runner->rerun(7, null, 1, 30.0, false);

        // A reduction replays the same seed a dozen times; only the campaign's
        // own runs belong in the log.
        self::assertFileDoesNotExist($log->path());
    }

    public function testStartupChoicesAreCapturedAndRepeatedDuringReduction(): void
    {
        $root = $this->workspace();
        $ini = $root . '/template.ini';
        $source = "precision={4-14}\nserialize_precision={5,6,7}\ninclude_path=\"{a b,c d}\"\nmemory_limit={16m-32m}\n";
        file_put_contents($ini, $source);
        $runner = $this->runner(
            $root,
            ['--php-ini', $ini, '--php-args=-d serialize_precision={10-17} -d memory_limit={32m-64m}'],
            [\dirname(__DIR__) . '/Fixtures/startup-child.php', '139'],
        );

        $first = $runner->spawn(0, null, 7);
        $second = $runner->spawn(1, null, 8);
        self::assertNotSame($first->phpIni, $second->phpIni);
        $job = $this->await($runner, $first);
        $this->await($runner, $second);
        self::assertSame(JobStatus::Crashed, $job->status);
        self::assertNotNull($job->reproDir);
        self::assertDirectoryDoesNotExist($job->workDir);
        self::assertSame($source, file_get_contents($ini));

        $captured = (string) file_get_contents($job->reproDir . '/php.ini');
        self::assertStringNotContainsString('{', $captured);
        $output = json_decode((string) file_get_contents($job->reproDir . '/stdout.log'), true);
        self::assertIsArray($output);
        self::assertSame($captured, $output['ini_contents']);
        self::assertContains($output['include_path'], ['a b', 'c d']);
        self::assertIsString($output['serialize_precision']);
        self::assertContains('serialize_precision=' . $output['serialize_precision'], $job->phpArgs);
        self::assertIsString($output['memory_limit']);
        self::assertContains('memory_limit=' . $output['memory_limit'], $job->phpArgs);
        self::assertGreaterThanOrEqual(32 * 1024 * 1024, (int) $output['memory_limit']);
        self::assertLessThanOrEqual(64 * 1024 * 1024, (int) $output['memory_limit']);
        $iniValues = parse_ini_string($captured);
        self::assertIsArray($iniValues);
        self::assertIsString($iniValues['memory_limit']);
        self::assertGreaterThanOrEqual(16 * 1024 * 1024, (int) $iniValues['memory_limit']);
        self::assertLessThanOrEqual(32 * 1024 * 1024, (int) $iniValues['memory_limit']);
        self::assertSame($job->phpArgs, $this->meta($job->reproDir)['php_args']);
        self::assertSame($job->argv, $this->meta($job->reproDir)['command']);
        $command = explode("\n", (string) file_get_contents($job->reproDir . '/command.txt'))[0];
        self::assertStringContainsString($job->reproDir . '/php.ini', $command);
        self::assertStringNotContainsString($job->workDir, $command);

        // Reduction must reuse the original snapshot, even if the user edits
        // the source while the campaign is running.
        file_put_contents($ini, "precision=99\n");
        $outcome = $runner->rerun(7, null, 1, 30.0, false);
        self::assertSame($captured, file_get_contents($outcome->workDir . '/php.ini'));
        self::assertSame($output, json_decode((string) file_get_contents($outcome->workDir . '/stdout.log'), true));
        $store = new ReproStore($root . '/out', new CorePattern('core.%e.%p', false), $root, $ini);
        $store->addMinimized($job->reproDir, $outcome, 1);
        self::assertSame($captured, file_get_contents($job->reproDir . '/minimized/php.ini'));
    }

    public function testPhpArgsInjectionWorksWithoutAnIniAndSuccessfulWorkIsCleaned(): void
    {
        $root = $this->workspace();
        $log = new RunLog($root . '/runs.log', 4242);
        $runner = $this->runner($root, ['--php-args=-d precision={4-4}'], [\dirname(__DIR__) . '/Fixtures/startup-child.php'], null, $log);
        $job = $this->await($runner, $runner->spawn(0, null, 7));
        self::assertSame(JobStatus::Passed, $job->status);
        self::assertNull($job->phpIni);
        self::assertDirectoryDoesNotExist($job->workDir);
        self::assertStringContainsString('"precision":"4"', (string) file_get_contents($log->path()));
    }

    #[DataProvider('memoryOutputs')]
    public function testMemoryLimitFailureIsCapturedFromEitherOutput(string $display, string $logFile): void
    {
        $root = $this->workspace();
        $log = new RunLog($root . '/runs.log', 4242);
        $runner = $this->runner(
            $root,
            ['--capture', 'memory', '--php-args=-d display_errors=' . $display . ' -d log_errors=0 -d html_errors=0'],
            [\dirname(__DIR__) . '/Fixtures/memory-child.php', '3'],
            null,
            $log,
        );
        $job = $this->await($runner, $runner->spawn(0, null, 7));
        self::assertSame(JobStatus::MemoryFailed, $job->status);
        self::assertSame(255, $job->exitCode);
        self::assertNotNull($job->reproDir);
        $meta = $this->meta($job->reproDir);
        self::assertSame('memory', $meta['kind']);
        self::assertTrue($meta['memory']);
        self::assertIsString($meta['memory_message']);
        self::assertStringContainsString('Allowed memory size', $meta['memory_message']);
        self::assertStringContainsString('Allowed memory size', (string) file_get_contents($job->reproDir . '/' . $logFile));
        self::assertStringContainsString(':: memory', (string) file_get_contents($log->path()));

        $outcome = $runner->rerun(7, null, 1, 10.0, false);
        self::assertSame('memory', $outcome->verdict->kind());
        self::assertNotNull($outcome->memory);
        $store = new ReproStore($root . '/out', new CorePattern('core.%e.%p', false), $root);
        $store->addMinimized($job->reproDir, $outcome, 1);
        self::assertSame($meta['memory_message'], $this->meta($job->reproDir . '/minimized')['memory_message']);
        self::assertSame('memory', $this->meta($job->reproDir . '/minimized')['kind']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function memoryOutputs(): iterable
    {
        yield 'stdout' => ['1', 'stdout.log'];
        yield 'stderr' => ['stderr', 'stderr.log'];
    }

    public function testMemoryFailureIsNotCapturedAsAnOrdinaryFailure(): void
    {
        $root = $this->workspace();
        $runner = $this->runner(
            $root,
            ['--capture', 'failures', '--php-args=-d display_errors=stderr -d log_errors=0'],
            [\dirname(__DIR__) . '/Fixtures/memory-child.php', '3'],
        );
        $job = $this->await($runner, $runner->spawn(0, null, 7));
        self::assertSame(JobStatus::Skipped, $job->status);
        self::assertSame('memory (not captured)', $job->note);
        self::assertTrue($job->failure);
        self::assertNull($job->reproDir);
    }

    private function await(JobRunner $runner, Job $job): Job
    {
        $deadline = microtime(true) + 30.0;
        while ($job->isRunning() && microtime(true) < $deadline) {
            usleep(20_000);
            $runner->poll($job);
        }
        self::assertFalse($job->isRunning(), 'the run never finished');

        return $job;
    }

    /** Wait until the still-running child has flushed something to stdout. */
    private function waitForOutput(Job $job, float $seconds = 30.0): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $job->workDir . '/stdout.log');
            if ((int) @filesize($job->workDir . '/stdout.log') > 0) {
                return true;
            }
            usleep(10_000);
        }

        return false;
    }

    /**
     * A child of ours is reaped by proc_close(), so "has exited" is visible in
     * /proc as the zombie state rather than through proc_get_status(), whose
     * first call would consume the exit code the runner still needs.
     */
    private function waitForExit(int $pid, float $seconds = 30.0): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            $stat = @file_get_contents("/proc/{$pid}/stat");
            if (!is_string($stat)) {
                return true;
            }
            if (preg_match('/\)\s+(\S)/', $stat, $matches) === 1 && $matches[1] === 'Z') {
                return true;
            }
            usleep(10_000);
        }

        return false;
    }

    /** @return array<mixed> */
    private function meta(string $dir): array
    {
        $decoded = json_decode((string) file_get_contents($dir . '/meta.json'), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param list<string> $harnessArgs
     * @param list<string> $command
     */
    private function runner(
        string $root,
        array $harnessArgs,
        array $command,
        ?string $rr = null,
        ?RunLog $runLog = null,
        int $steps = 1,
        ?string $setsid = null,
    ): JobRunner {
        $options = HarnessOptions::parse([...$harnessArgs, '--steps', (string) $steps, '--', ...$command]);
        $store = new ReproStore($root . '/out', new CorePattern('core.%e.%p', false), $root, null, 4242);

        return new JobRunner(
            $options,
            PHP_BINARY,
            $options->phpArgs,
            $root,
            new CommandTemplate($command),
            $store,
            $root . '/work',
            $rr,
            'php test',
            $setsid,
            $runLog,
        );
    }

    /**
     * A template that runs the child fixture: exit with $code after $sleep
     * seconds.
     *
     * @return list<string>
     */
    private function child(int $code, float $sleep = 0.0): array
    {
        return ['php', \dirname(__DIR__) . '/Fixtures/harness-child.php', (string) $code, (string) $sleep];
    }

    private function fakeRr(string $variant): string
    {
        $path = \dirname(__DIR__) . '/Fixtures/fake-rr-' . $variant . '.sh';
        self::assertFileExists($path);
        @chmod($path, 0o755);

        return $path;
    }

    private function workspace(): string
    {
        $this->root = sys_get_temp_dir() . '/redis-client-tester-runner-' . getmypid() . '-' . mt_rand();
        Fs::ensureDir($this->root);

        return $this->root;
    }
}
