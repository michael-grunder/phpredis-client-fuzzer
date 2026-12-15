<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Sapi;

use Mgrunder\RedisClientTester\Cli\ExitCode;
use Mgrunder\RedisClientTester\Harness\CoreBacktrace;
use Mgrunder\RedisClientTester\Harness\CorePattern;
use Mgrunder\RedisClientTester\Harness\ReproStore;
use Mgrunder\RedisClientTester\Harness\RrTrace;
use Mgrunder\RedisClientTester\Harness\SanitizerReport;

/**
 * One server lifetime, including concurrent requests, idle periods and worker supervision.
 * @phpstan-type ProcessState array{pid: int, role: string, state: string, threads?: int, exit_code: ?int, signal: ?int, wait_status: ?int, core_dumped: ?bool, source: string, phase: string, observed_at: float}
 * @phpstan-type PoolState array{workers_alive: int, workers_expected: int, parent_alive: bool, extra_threads?: ?int, processes: list<ProcessState>, reason: ?string}
 */
final class Server
{
    /** @var resource|null */
    private $process = null;
    /** @var resource|null */
    private $log = null;
    /** @var array<int, true> */
    private array $pids = [];
    private int $pid = 0;
    private int $failure = 0;
    private int $stopped = 0;
    private string $address = '';
    public private(set) string $listenAddress = '';
    private string $token;
    /** @var array<int, ProcessState> */
    private array $states = [];
    private bool $shuttingDown = false;
    private ?string $reason = null;
    /** @var PoolState|null */
    private ?array $beforeShutdown = null;
    private int $startedAt = 0;
    /** @var array<int, string> */
    private array $coreDirectories = [];
    /** @var list<string> */
    private array $cores = [];
    /** @var array<int, CoreBacktrace> */
    private array $backtraces = [];
    /** @var \Generator<int, resource, void, int>|null */
    private ?\Generator $healing = null;
    private int $healAttempt = 0;
    private float $nextHeal = 0;
    private float $nextGroupScan = 0;
    private readonly ?int $threads;

    public function __construct(
        private readonly string $directory,
        private readonly int $workers,
        private readonly int $concurrency,
        private readonly int $idleMs,
        private readonly float $timeout,
        private readonly bool $forwardOutput = true,
        private readonly bool $stopOnWorkerExit = true,
        private readonly ?CorePattern $corePattern = null,
        private readonly ?string $rrTrace = null,
        private readonly bool $heal = false,
        ?int $threads = null,
        private readonly string $php = PHP_BINARY,
    ) {
        $this->threads = self::configuredThreads($threads, $heal);
        self::validateWorkers($workers, $heal);
        if ($concurrency < 1
            || $concurrency > self::maxConcurrency($workers, $this->threads)
            || $idleMs < 0 || $idleMs > 60000 || !is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('invalid SAPI server limits');
        }
        if ($corePattern !== null && !$corePattern->isPiped() && !$corePattern->isolatesByPid()) {
            throw new \InvalidArgumentException('core_pattern must contain %p');
        }
        if ($heal && $stopOnWorkerExit) {
            throw new \InvalidArgumentException('--heal cannot be combined with --stop-on-worker-exit');
        }
        $this->token = hash('sha256', $directory);
    }

    public static function configuredThreads(?int $threads, bool $heal = false): ?int
    {
        $value = $threads ?? getenv('PHP_CLI_SERVER_THREADS');
        if ($value === false) {
            return null;
        }
        $count = filter_var($value, FILTER_VALIDATE_INT);
        if ($count === false || $count < 2 || $count > 128) {
            throw new \InvalidArgumentException('--threads (PHP_CLI_SERVER_THREADS) must be 2..128');
        }
        if ($heal) {
            throw new \InvalidArgumentException('--heal cannot fork a threaded PHP server');
        }
        return $count;
    }

    public static function validateWorkers(int $workers, bool $heal = false): void
    {
        if ($workers < 0 || $workers === 1 || $workers > 128) {
            throw new \InvalidArgumentException('--workers must be 0 or 2..128');
        }
        if ($heal && $workers === 0) {
            throw new \InvalidArgumentException('--heal requires forked workers');
        }
    }

    public static function maxConcurrency(int $workers, ?int $threads): int
    {
        return $threads === null ? max(1, $workers) : min(128, ($workers + 1) * ($threads + 1));
    }

    public static function phpBinary(string $path): string
    {
        $php = realpath($path);
        if ($php === false || !is_file($php) || !is_executable($php)) {
            throw new \InvalidArgumentException("--php requires an executable file: {$path}");
        }
        return $php;
    }

    public static function assertSupported(): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || !is_dir('/proc/self')
            || !function_exists('pcntl_signal') || !function_exists('posix_kill')
            || !is_executable('/usr/bin/setsid')) {
            throw new \RuntimeException('SAPI runs require Linux /proc, pcntl, posix and /usr/bin/setsid');
        }
    }

    public static function write(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents) !== strlen($contents)) {
            throw new \RuntimeException("cannot write {$path}");
        }
    }

    /**
     * @internal Harness fallback when the supervisor itself crashes or is killed.
     * @param (\Closure(): void)|null $heartbeat
     */
    public static function stopOrphans(string $directory, bool $force = false, ?\Closure $heartbeat = null): void
    {
        if (!function_exists('posix_kill')) {
            return;
        }
        $pids = @file($directory . '/pids.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($pids === false || !isset($pids[0]) || !ctype_digit($pids[0]) || (int) $pids[0] <= 1) {
            return;
        }
        $group = (int) $pids[0];
        // A parent can die before tick() records its workers; find surviving group members too.
        $stats = glob('/proc/[0-9]*/stat') ?: [];
        foreach ($stats as $path) {
            $stat = @file_get_contents($path);
            if ($stat === false || $stat === '') {
                continue;
            }
            $fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));
            if ($fields[0] !== 'Z' && ($fields[2] ?? '') === (string) $group && ($fields[3] ?? '') === (string) $group) {
                if ($force) {
                    @posix_kill(-$group, SIGKILL);
                    return;
                }
                @posix_kill(-$group, SIGTERM);
                $deadline = microtime(true) + 0.5;
                while (@posix_kill(-$group, 0) && microtime(true) < $deadline) {
                    $heartbeat?->__invoke();
                    usleep(10000);
                }
                @posix_kill(-$group, SIGKILL);
                return;
            }
        }
    }

    /**
     * @param list<string> $paths
     * @param list<string> $phpArgs
     * @param list<string> $prefix
     * @param (\Closure(string, string): bool)|null $heartbeat Keep serving while this returns true.
     */
    public function run(
        array $paths,
        array $phpArgs = [],
        array $prefix = [],
        ?\Closure $heartbeat = null,
        string $host = '127.0.0.1',
    ): int {
        self::assertSupported();
        $router = "<?php\n";
        if ($heartbeat !== null) {
            $this->token = bin2hex(random_bytes(32));
            $router .= 'if (str_starts_with($_SERVER["REQUEST_URI"], "/relay-cache/")) {' . "\n"
                . 'require_once ' . var_export(__DIR__ . '/RelayCacheInspector.php', true) . ";\n"
                . '\\' . RelayCacheInspector::class . '::serve(__DIR__, '
                . var_export(RelayCacheInspector::credential($this->token), true) . "); return; }\n";
        }
        $router .= 'if (($_SERVER["HTTP_X_FUZZER_TOKEN"] ?? "") !== ' . var_export($this->token, true)
            . ') { http_response_code(403); return; }' . "\n"
            . 'header("X-Fuzzer-Run: ' . $this->token . '");' . "\n"
            . 'header("X-Fuzzer-Pid: " . getmypid());' . "\n";
        if ($this->heal) {
            $router .= 'if (!function_exists("pcntl_fork")) { http_response_code(500); '
                . 'error_log("--heal requires pcntl_fork in the server PHP"); return; }' . "\n";
        }
        if ($this->threads !== null) {
            $router .= '$expectedThreads = ' . (1 + $this->threads) . ";\n" . <<<'PHP'
if ($_SERVER["REQUEST_URI"] === "/ready") {
    // The first serving thread may accept the probe while PHP starts its peers.
    $deadline = microtime(true) + 1;
    while (!PHP_ZTS || count(glob('/proc/self/task/[0-9]*') ?: []) < $expectedThreads) {
        if (!PHP_ZTS || microtime(true) >= $deadline) {
            error_log('--threads requires a ZTS CLI server with PHP_CLI_SERVER_THREADS support');
            http_response_code(500);
            return;
        }
        usleep(10000);
    }
}

PHP;
        }
        $router .= 'if ($_SERVER["REQUEST_URI"] === "/ready") { header("X-Fuzzer-Exit: 0"); echo "ready"; return; }' . "\n";
        $router .= $heartbeat !== null ? SoakRouter::source($this->heal ? $this->workers : 0)
            : '$paths = ' . var_export(array_map(static fn (string $path): string => '/' . $path, $paths), true) . ";\n"
                . 'if (!in_array($_SERVER["REQUEST_URI"], $paths, true)) { http_response_code(404); return; }' . "\n"
                . 'require __DIR__ . $_SERVER["REQUEST_URI"];' . "\n";
        self::write($this->directory . '/router.php', $router);
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $host = "[{$host}]";
        } elseif (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false || $host === '') {
            throw new \InvalidArgumentException('--host requires a local IP address or hostname');
        }
        $socket = @stream_socket_server("tcp://{$host}:0", $errno, $error);
        if ($socket === false) {
            throw new \RuntimeException("cannot allocate HTTP port on {$host}: {$error}");
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        if ($address === false) {
            throw new \RuntimeException('cannot read allocated HTTP port');
        }
        $this->listenAddress = $address;
        // A wildcard is a bind address. Use loopback for local probes and workloads.
        $port = parse_url('http://' . $address, PHP_URL_PORT);
        $this->address = match (parse_url('http://' . $address, PHP_URL_HOST)) {
            '0.0.0.0' => "127.0.0.1:{$port}",
            '[::]' => "[::1]:{$port}",
            default => $address,
        };
        $argv = ['/usr/bin/setsid', ...$prefix, $this->php, ...$phpArgs,
            '-S', $address, '-t', $this->directory, $this->directory . '/router.php'];
        $env = getenv();
        if ($this->workers === 0) {
            unset($env['PHP_CLI_SERVER_WORKERS']);
            $settings = 'env -u PHP_CLI_SERVER_WORKERS';
        } else {
            $env['PHP_CLI_SERVER_WORKERS'] = (string) $this->workers;
            $settings = 'PHP_CLI_SERVER_WORKERS=' . $this->workers;
        }
        if ($this->threads !== null) {
            $env['PHP_CLI_SERVER_THREADS'] = (string) $this->threads;
            $settings .= ' PHP_CLI_SERVER_THREADS=' . $this->threads;
        }
        self::write($this->directory . '/server-command.txt',
            $settings . ' ' . ReproStore::formatCommand($argv) . "\n");
        $previousAsync = pcntl_async_signals(true);
        $handlers = [];
        foreach ([SIGINT, SIGTERM] as $signal) {
            $handlers[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, function (int $received): void { $this->stopped = $received; });
        }
        try {
            $code = $this->serve($paths, $argv, $env, $heartbeat);
        } catch (\RuntimeException $error) {
            $this->reason ??= $error->getMessage();
            fwrite(STDERR, $error->getMessage() . "\n");
            $code = $error->getCode() === ExitCode::TIMEOUT ? ExitCode::TIMEOUT : ExitCode::FAILURE;
        } finally {
            $this->healing = null;
            $shutdownCode = $this->stop();
            foreach ($handlers as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
            pcntl_async_signals($previousAsync);
        }
        // Scan incrementally: long-lived servers can accumulate weeks of diagnostics.
        $reportedError = SanitizerReport::scan($this->directory . '/server.stderr.log') !== null;
        $diagnostics = @fopen($this->directory . '/server.stderr.log', 'r');
        if ($diagnostics !== false) {
            while (($line = fgets($diagnostics, 16384)) !== false) {
                if (preg_match('/PHP (?:Fatal|Parse) error:|ERROR SUMMARY: [1-9][0-9,]* errors/', $line) === 1) {
                    $reportedError = true;
                    break;
                }
            }
            fclose($diagnostics);
        }
        $code = $this->failure ?: ($code ?: $shutdownCode);
        if ($reportedError && ($this->reason === null || $this->reason === 'run completed')) {
            $this->reason = 'PHP fatal, sanitizer or Valgrind diagnostic in server.stderr.log';
        }
        return $code === 0 && $reportedError ? ExitCode::FAILURE : $code;
    }

    /**
     * @param list<string> $paths
     * @param list<string> $argv
     * @param array<string, string> $env
     * @param (\Closure(string, string): bool)|null $heartbeat
     */
    private function serve(array $paths, array $argv, array $env, ?\Closure $heartbeat): int
    {
        $this->startedAt = time();
        $process = proc_open($argv, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $this->directory . '/server.stdout.log', 'w'],
            2 => ['file', $this->directory . '/server.stderr.log', 'w'],
        ], $pipes, null, $env);
        if (!is_resource($process)) {
            throw new \RuntimeException('cannot launch PHP server');
        }
        $this->process = $process;
        $this->pid = proc_get_status($this->process)['pid'];
        self::write($this->directory . '/pids.txt', $this->pid . "\n");
        $log = fopen($this->directory . '/server.stderr.log', 'r');
        if ($log === false) {
            throw new \RuntimeException('cannot read server diagnostics');
        }
        $this->log = $log;
        $deadline = microtime(true) + $this->timeout;
        $ready = false;
        do {
            $this->tick();
            if ($this->failure !== 0 || $this->stopped !== 0) {
                return $this->failure ?: 128 + $this->stopped;
            }
            $probe = @stream_socket_client('tcp://' . $this->address, $errno, $error, 0.05);
            if (is_resource($probe)) {
                fclose($probe);
                $ready = true;
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        if (!$ready) {
            throw new \RuntimeException('PHP server readiness timed out', ExitCode::TIMEOUT);
        }
        // Verify identity before sending any workload to a potentially raced port.
        $code = $this->batch(['ready']);
        if ($code !== 0) {
            return $code;
        }
        if ($heartbeat !== null) {
            do {
                $this->tick();
                if ($this->failure !== 0 || $this->stopped !== 0) {
                    return $this->failure ?: 128 + $this->stopped;
                }
                if ($this->heal) {
                    $this->heal();
                }
                if (!$heartbeat($this->address, $this->token)) {
                    return 0;
                }
                usleep(100000);
            } while (true);
        }
        foreach (array_chunk($paths, max(1, $this->concurrency)) as $batch) {
            $code = $this->batch($batch);
            if ($code !== 0) {
                return $code;
            }
            $until = microtime(true) + $this->idleMs / 1000;
            do {
                $this->tick();
                if ($this->failure !== 0 || $this->stopped !== 0) {
                    return $this->failure ?: 128 + $this->stopped;
                }
                usleep(1000);
            } while (microtime(true) < $until);
        }
        return 0;
    }

    /** @param list<string> $paths */
    private function batch(array $paths): int
    {
        /** @var array<int, resource> $sockets */
        $sockets = [];
        /** @var array<int, resource> $responses */
        $responses = [];
        $deadline = microtime(true) + $this->timeout;
        try {
            foreach ($paths as $index => $path) {
                $socket = @stream_socket_client('tcp://' . $this->address, $errno, $error, min(1.0, $this->timeout));
                if ($socket === false) {
                    throw new \RuntimeException("HTTP connection failed: {$error}");
                }
                $sockets[$index] = $socket;
                $response = fopen($this->directory . '/' . $path . '.http', 'x+');
                if ($response === false) {
                    throw new \RuntimeException('cannot create HTTP response log');
                }
                $responses[$index] = $response;
                $request = "GET /{$path} HTTP/1.0\r\nHost: {$this->address}\r\nX-Fuzzer-Token: {$this->token}\r\nConnection: close\r\n\r\n";
                if (fwrite($socket, $request) !== strlen($request)) {
                    throw new \RuntimeException('could not send complete HTTP request');
                }
                stream_set_blocking($socket, false);
            }
            $code = 0;
            while ($sockets !== []) {
                $this->tick();
                if ($this->failure !== 0 || $this->stopped !== 0) {
                    return $this->failure ?: 128 + $this->stopped;
                }
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException('HTTP batch timed out', ExitCode::TIMEOUT);
                }
                $read = array_values($sockets);
                $write = $except = [];
                if (@stream_select($read, $write, $except, 0, 20000) === false) {
                    continue;
                }
                foreach ($sockets as $index => $socket) {
                    if (!in_array($socket, $read, true)) {
                        continue;
                    }
                    if (stream_copy_to_stream($socket, $responses[$index]) === false) {
                        throw new \RuntimeException('cannot capture HTTP response');
                    }
                    if (feof($socket)) {
                        fclose($socket);
                        unset($sockets[$index]);
                        rewind($responses[$index]);
                        $headers = '';
                        while (($line = fgets($responses[$index], 8192)) !== false && $line !== "\r\n") {
                            $headers .= $line;
                            if (strlen($headers) > 65536) {
                                throw new \RuntimeException('oversized HTTP headers');
                            }
                        }
                        if ((!str_starts_with($headers, 'HTTP/1.0 200 ') && !str_starts_with($headers, 'HTTP/1.1 200 '))
                            || !str_contains($headers, 'X-Fuzzer-Run: ' . $this->token . "\r\n")
                            || preg_match('/^X-Fuzzer-Exit: (0|1|78)\r$/m', $headers, $match) !== 1) {
                            $code = ExitCode::FAILURE;
                            fwrite(STDERR, "incomplete or failed HTTP request: {$paths[$index]}\n");
                        } elseif ($code === 0) {
                            $code = (int) $match[1];
                        }
                        if ($paths[$index] !== 'ready') {
                            fpassthru($responses[$index]);
                        }
                    }
                }
            }
            $this->tick();
            return $this->failure ?: $code;
        } finally {
            foreach ([...$sockets, ...$responses] as $stream) {
                fclose($stream);
            }
        }
    }

    private function tick(): void
    {
        foreach ($this->backtraces as $index => $backtrace) {
            if ($backtrace->poll()) {
                unset($this->backtraces[$index]);
            }
        }
        $this->forwardLog();
        if (!is_resource($this->process)) {
            return;
        }
        $status = proc_get_status($this->process);
        $queue = [];
        if ($this->heal && microtime(true) >= $this->nextGroupScan) {
            $this->nextGroupScan = microtime(true) + 1;
            // A replacement can be reparented before its forking worker is discovered.
            foreach (glob('/proc/[0-9]*/stat') ?: [] as $path) {
                $stat = @file_get_contents($path);
                if ($stat === false || $stat === '') {
                    continue;
                }
                $fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));
                if (($fields[2] ?? '') === (string) $this->pid && ($fields[3] ?? '') === (string) $this->pid) {
                    $queue[] = (int) basename(dirname($path));
                }
            }
        }
        $queue[] = $this->pid;
        $visited = [];
        $changed = false;
        while ($queue !== []) {
            $pid = array_pop($queue);
            if (isset($visited[$pid])) {
                continue;
            }
            $visited[$pid] = true;
            if (!isset($this->pids[$pid])) {
                $this->pids[$pid] = true;
                $changed = true;
            }
            $children = @file_get_contents("/proc/{$pid}/task/{$pid}/children");
            foreach (explode(' ', trim($children === false ? '' : $children)) as $child) {
                if (ctype_digit($child)) {
                    $queue[] = (int) $child;
                }
            }
        }
        if ($changed && !$this->shuttingDown) {
            self::write($this->directory . '/pids.txt', implode("\n", array_keys($this->pids)) . "\n");
        }
        foreach ($this->pids as $pid => $_) {
            if (isset($this->states[$pid]) && $this->states[$pid]['state'] !== 'running') {
                continue;
            }
            if ($this->corePattern !== null) {
                $cwd = @readlink("/proc/{$pid}/cwd");
                if ($cwd !== false) {
                    $this->coreDirectories[$pid] = $cwd;
                }
            }
            $stat = @file_get_contents("/proc/{$pid}/stat");
            // comm can contain spaces and parentheses; fields after its final ')' start at field 3.
            $fields = $stat === false ? [] : explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));
            if (($fields[0] ?? '') === 'Z' && isset($fields[49])) {
                $wait = (int) $fields[49];
                $signal = $wait & 127;
                $this->observe($pid, 'exited', $signal === 0 ? $wait >> 8 : null,
                    $signal === 0 ? null : $signal, $wait, ($wait & 128) !== 0, '/proc/stat');
            } elseif ($pid === $this->pid && !$status['running']) {
                $this->observe($pid, 'exited', $status['signaled'] || $status['exitcode'] < 0 ? null : $status['exitcode'],
                    $status['signaled'] ? $status['termsig'] : null, null, null, 'proc_get_status');
            } elseif ($stat === false || $stat === '') {
                $this->observe($pid, 'missing', null, null, null, null, '/proc/stat unavailable');
            } elseif (!isset($this->states[$pid])) {
                $this->observe($pid, 'running', null, null, null, null, '/proc/stat');
            }
            if (isset($fields[17]) && $this->states[$pid]['state'] === 'running') {
                $this->states[$pid]['threads'] = (int) $fields[17]; // num_threads, field 20.
            }
        }
    }

    private function heal(): void
    {
        try {
            if ($this->healing === null) {
                if (microtime(true) < $this->nextHeal || $this->snapshot()['workers_alive'] >= $this->workers) {
                    return;
                }
                $this->healAttempt++;
                $this->event(['event' => 'heal_request', 'attempt' => $this->healAttempt, 'observed_at' => microtime(true)]);
                $this->healing = (new Request($this->address, $this->token, $this->timeout))->exchange(
                    'heal', $this->directory . '/heal-' . $this->healAttempt . '.http', fn (): int => $this->stopped, false,
                );
            } else {
                $this->healing->next();
            }
            if ($this->healing->valid()) {
                return;
            }
            if ($this->healing->getReturn() !== 0) {
                throw new \RuntimeException('healing request failed');
            }
            $this->event(['event' => 'heal_complete', 'attempt' => $this->healAttempt, 'observed_at' => microtime(true)]);
        } catch (\RuntimeException $error) {
            $this->event(['event' => 'heal_failed', 'attempt' => $this->healAttempt,
                'error' => $error->getMessage(), 'observed_at' => microtime(true)]);
            fwrite(STDERR, 'SAPI healing: ' . $error->getMessage() . "\n");
        }
        $this->healing = null;
        $this->nextHeal = microtime(true) + 1;
    }

    private function observe(int $pid, string $state, ?int $exit, ?int $signal, ?int $wait, ?bool $core, string $source): void
    {
        // With zero forks, descendants such as rr's PHP tracee are not pool workers.
        $childRole = $this->workers === 0 ? 'child' : 'worker';
        $record = ['pid' => $pid, 'role' => $pid === $this->pid ? 'parent' : $childRole, 'state' => $state,
            'exit_code' => $exit, 'signal' => $signal, 'wait_status' => $wait, 'core_dumped' => $core,
            'source' => $source, 'phase' => $this->shuttingDown ? 'shutdown' : 'running', 'observed_at' => microtime(true)];
        $this->states[$pid] = $record;
        $this->event($record);
        if ($state !== 'running') {
            // A reaped worker may have left a dump even when its wait status is unavailable.
            $this->collectCores($pid);
        }
        if ($state !== 'running' && !$this->shuttingDown && $this->failure === 0
            && ($pid === $this->pid || $this->stopOnWorkerExit)) {
            $this->failure = $signal !== null ? 128 + $signal : max(1, $exit ?? 1);
            $outcome = $signal !== null ? 'signal ' . $signal
                : ($exit !== null ? 'exit code ' . $exit : 'exit status unavailable (process disappeared or was reaped)');
            $this->reason ??= "{$record['role']} PID {$pid}: {$outcome}; stopping the remaining pool";
        }
    }

    private function collectCores(int $pid): void
    {
        if ($this->corePattern === null) {
            return;
        }
        foreach ($this->corePattern->globsForPid($pid, $this->coreDirectories[$pid] ?? (getcwd() ?: $this->directory)) as $pattern) {
            foreach (glob($pattern) ?: [] as $source) {
                // Exclude stale dumps from a previous owner of this PID and symbolic links.
                if (!is_file($source) || is_link($source) || filemtime($source) < $this->startedAt) {
                    continue;
                }
                $directory = $this->directory . '/cores/' . $pid;
                $path = $directory . '/' . basename($source);
                $input = @fopen($source, 'rb');
                $output = false;
                if ($input !== false && (is_dir($directory) || @mkdir($directory, 0o700, true))) {
                    $output = @fopen($path, 'xb');
                }
                $copied = false;
                if ($input !== false && $output !== false) {
                    $stat = fstat($input);
                    $bytes = stream_copy_to_stream($input, $output);
                    $copied = $stat !== false && $bytes === $stat['size'] && fflush($output);
                }
                if ($input !== false) {
                    fclose($input);
                }
                if ($output !== false) {
                    $copied = fclose($output) && $copied;
                }
                $this->event(['event' => $copied ? 'core_collected' : 'core_collection_failed',
                    'pid' => $pid, 'source' => $source, 'path' => $path, 'observed_at' => microtime(true)]);
                if ($copied) {
                    $this->cores[] = $path;
                    $backtrace = CoreBacktrace::start($path, $this->php);
                    if ($backtrace !== null) {
                        $this->backtraces[] = $backtrace;
                    }
                } else {
                    fwrite(STDERR, "cannot collect core {$source}; original retained; destination {$path} may be partial or already exist\n");
                }
            }
        }
    }

    /** @param array<string, mixed> $event */
    private function event(array $event): void
    {
        $line = json_encode($event, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        if (file_put_contents($this->directory . '/processes.jsonl', $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            $this->reason ??= 'cannot record SAPI process event';
            $this->failure = $this->failure ?: ExitCode::FAILURE;
            fwrite(STDERR, "cannot record SAPI process event; see {$this->directory}\n");
        }
    }

    /** @return PoolState */
    public function snapshot(): array
    {
        $workers = 0;
        $parent = false;
        foreach ($this->states as $process) {
            if ($process['state'] === 'running') {
                if ($process['role'] === 'parent') {
                    $parent = true;
                } elseif ($process['role'] === 'worker') {
                    $workers++;
                }
            }
        }
        return ['workers_alive' => $workers, 'workers_expected' => $this->workers, 'parent_alive' => $parent,
            'extra_threads' => $this->threads, 'processes' => array_values($this->states),
            'reason' => $this->reason];
    }

    /** @return array{pool: PoolState, before_shutdown: ?PoolState, stderr_tail: string, rr_trace: ?string, rr_problem: ?string, cores: list<string>} */
    public function report(): array
    {
        $tail = '';
        $log = @fopen($this->directory . '/server.stderr.log', 'r');
        if ($log !== false) {
            $size = fstat($log);
            if ($size !== false) {
                fseek($log, max(0, $size['size'] - 8192));
                $tail = stream_get_contents($log, 8192) ?: '';
            }
            fclose($log);
        }
        return ['pool' => $this->snapshot(), 'before_shutdown' => $this->beforeShutdown, 'stderr_tail' => $tail,
            'rr_trace' => $this->rrTrace, 'rr_problem' => $this->rrTrace === null ? null
                : (RrTrace::fatalError($this->directory . '/server.stderr.log') ?? RrTrace::problem($this->rrTrace)),
            'cores' => $this->cores];
    }

    private function forwardLog(): void
    {
        if (is_resource($this->log)) {
            $chunk = stream_get_contents($this->log, 65536);
            if ($this->forwardOutput && $chunk !== false && $chunk !== '') {
                fwrite(STDERR, $chunk);
            }
        }
    }

    private function stop(): int
    {
        $code = 0;
        $process = $this->process;
        if (is_resource($process)) {
            try {
                $this->tick();
            } catch (\RuntimeException $error) {
                $this->reason ??= $error->getMessage();
                $this->failure = $this->failure ?: ExitCode::FAILURE;
            }
            $this->beforeShutdown = $this->snapshot();
            $this->reason ??= $this->stopped !== 0 ? 'supervisor received signal ' . $this->stopped : 'run completed';
            $this->shuttingDown = true;
            $this->event(['event' => 'shutdown_signal', 'signal' => SIGINT, 'process_group' => $this->pid,
                'observed_at' => microtime(true), 'reason' => $this->reason]);
            // PHP's server handles SIGINT with normal teardown, including coverage destructors.
            $this->signalServer(SIGINT);
            $deadline = microtime(true) + $this->timeout;
            do {
                usleep(10000);
                $this->tick();
                $status = proc_get_status($process);
            } while (($status['running'] || $this->hasLiveWorkers()) && microtime(true) < $deadline);
            $code = $status['running'] || $this->hasLiveWorkers() ? ExitCode::TIMEOUT : max(0, $status['exitcode']);
            if ($status['signaled'] && !in_array($status['termsig'], [SIGINT, SIGTERM, SIGKILL], true)) {
                $code = 128 + $status['termsig'];
            }
            if ($status['running'] || $this->hasLiveWorkers()) {
                $this->event(['event' => 'shutdown_signal', 'signal' => SIGKILL, 'process_group' => $this->pid,
                    'observed_at' => microtime(true)]);
            }
            $this->signalServer(SIGKILL);
            $deadline = microtime(true) + ($this->rrTrace !== null ? $this->timeout : 0.5);
            do {
                usleep(10000);
                $this->tick();
            } while ($this->hasLiveWorkers() && microtime(true) < $deadline);
            if ($this->rrTrace !== null && proc_get_status($process)['running']) {
                // A stuck recorder must not leave the supervisor hanging indefinitely.
                @posix_kill(-$this->pid, SIGKILL);
                proc_terminate($process, SIGKILL);
            }
            proc_close($process);
            $this->process = null;
        }
        $this->forwardLog();
        if (is_resource($this->log)) {
            fclose($this->log);
            $this->log = null;
        }
        foreach ($this->backtraces as $backtrace) {
            $backtrace->finish();
        }
        $this->backtraces = [];
        return $code;
    }

    private function signalServer(int $signal): void
    {
        if ($this->rrTrace !== null) {
            foreach ($this->states as $pid => $state) {
                if ($pid !== $this->pid && $state['state'] === 'running') {
                    @posix_kill($pid, $signal);
                }
            }
        } elseif ($this->pid > 0) {
            @posix_kill(-$this->pid, $signal);
            if (is_resource($this->process)) {
                proc_terminate($this->process, $signal);
            }
        }
    }

    private function hasLiveWorkers(): bool
    {
        foreach ($this->pids as $pid => $_) {
            $stat = @file_get_contents('/proc/' . $pid . '/stat');
            // /proc can return an empty read while a zombie is being reaped.
            if ($stat !== false && $stat !== '' && substr($stat, (int) strrpos($stat, ')') + 2, 1) !== 'Z') {
                return true;
            }
        }
        return false;
    }
}
