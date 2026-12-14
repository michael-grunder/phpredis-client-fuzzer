<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Cli;

use Mgrunder\RedisClientTester\Harness\CoreBacktrace;
use Mgrunder\RedisClientTester\Harness\CorePattern;
use Mgrunder\RedisClientTester\Harness\Fs;
use Mgrunder\RedisClientTester\Harness\PhpStartupTemplate;
use Mgrunder\RedisClientTester\Harness\ProcessEnvironment;
use Mgrunder\RedisClientTester\Harness\ReproStore;
use Mgrunder\RedisClientTester\Harness\RrTrace;
use Mgrunder\RedisClientTester\Sapi\ClientMonitor;
use Mgrunder\RedisClientTester\Sapi\RelayCacheInspector;
use Mgrunder\RedisClientTester\Sapi\Request;
use Mgrunder\RedisClientTester\Sapi\RequestScript;
use Mgrunder\RedisClientTester\Sapi\Server;
use Mgrunder\RedisClientTester\Sapi\ServerDiscovery;
use Mgrunder\RedisClientTester\Sapi\SoakMonitor;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** Independent long-lived server and continuous, locally generated HTTP workloads. */
final class SapiSoakApplication
{
    private const MAX_EMPTY_REQUESTS = 3;
    private const SERVER_VALUES = ['host', 'workers', 'threads', 'php', 'directory',
        'php-arg', 'php-ini', 'server-prefix', 'request-timeout', 'history',
        'seed', 'env', 'rr-env'];
    private const SERVER_FLAGS = ['help', 'daemon', 'no-tui', 'json',
        'stop-on-worker-exit', 'heal', 'rr', 'rr-chaos', 'keep-work'];
    private const SERVER_REPEATABLE = ['php-arg', 'server-prefix', 'env', 'rr-env'];
    private const CLIENT_VALUES = ['directory', 'server', 'requests', 'jobs',
        'idle-ms', 'request-timeout'];
    private const CLIENT_FLAGS = ['help', 'keep-work', 'continue-on-failure',
        'no-tui', 'stop-on-timeout'];

    /**
     * @param array<string, mixed> $values
     * @return list<string>
     */
    public static function configurationArguments(string $mode, array $values): array
    {
        return $mode === 'serve'
            ? YamlConfiguration::options($values, self::SERVER_VALUES,
                self::SERVER_FLAGS, self::SERVER_REPEATABLE)
            : YamlConfiguration::options($values, self::CLIENT_VALUES,
                self::CLIENT_FLAGS, []);
    }

    public function __construct(private readonly string $autoload)
    {
    }

    /**
     * @param list<string> $arguments
     * @param string|null $preparedDirectory Internal daemon handoff of a freshly claimed directory.
     */
    public function run(array $arguments, ?string $preparedDirectory = null): int
    {
        $directory = null;
        $started = false;
        $detached = false;
        $server = null;
        $json = false;
        try {
            $mode = array_shift($arguments);
            if ($mode === 'info' || $mode === 'list') {
                return $this->inspect($mode, $arguments);
            }
            if ($mode === 'client') {
                return $this->client(YamlConfiguration::expand($arguments, 'client'));
            }
            if ($mode !== 'serve') {
                throw new \InvalidArgumentException('expected serve, client, info or list');
            }
            $arguments = YamlConfiguration::expand($arguments, 'serve');
            $options = Options::parse($arguments, self::SERVER_VALUES,
                self::SERVER_FLAGS, self::SERVER_REPEATABLE);
            if ($options->has('help')) {
                echo self::HELP;
                return 0;
            }
            $json = $options->has('json');
            $heal = $options->has('heal');
            if ($heal && $options->has('stop-on-worker-exit')) {
                throw new \InvalidArgumentException('--heal cannot be combined with --stop-on-worker-exit');
            }
            Server::assertSupported();
            $workers = $options->integer('workers', 4);
            Server::validateWorkers($workers, $heal);
            $threads = Server::configuredThreads($options->optionalInteger('threads'), $heal);
            $php = Server::phpBinary($options->string('php', PHP_BINARY));
            $history = $options->integer('history', 10);
            $timeout = $options->number('request-timeout', 30);
            if ($history < 1 || $history > 1000
                || !is_finite($timeout) || $timeout <= 0) {
                throw new \InvalidArgumentException('require history 1..1000 and positive finite request-timeout');
            }
            $core = CorePattern::fromSystem();
            if ($core === null || (!$core->isPiped() && !$core->isolatesByPid())) {
                throw new \RuntimeException('core_pattern must contain %p to isolate SAPI worker dumps (e.g. /tmp/core.%e.%p.%t)');
            }
            if ($core->isPiped()) {
                fwrite(STDERR, "warning: core_pattern pipes to a handler; core files cannot be collected automatically\n");
            }
            $env = ProcessEnvironment::assignments($options->repeated('env', splitCommas: false));
            $rrEnv = RrTrace::environment($options->repeated('rr-env', splitCommas: false));
            $rr = $options->has('rr') || $options->has('rr-chaos') || $rrEnv !== [];
            $rrBinary = null;
            if ($rr) {
                foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '') as $path) {
                    if ($path !== '' && is_file($path . '/rr') && is_executable($path . '/rr')) {
                        $rrBinary = realpath($path . '/rr');
                        break;
                    }
                }
                if (!$rrBinary) {
                    throw new \RuntimeException('--rr requires the rr binary on PATH');
                }
            }
            $seed = $options->integer('seed', 0);
            $startup = new PhpStartupTemplate($options->repeated('php-arg', splitCommas: false), $options->nullableString('php-ini'));
            if ($preparedDirectory === null) {
                $requestedDirectory = $options->string('directory', sys_get_temp_dir() . '/redis-client-tester-soak-' . bin2hex(random_bytes(8)));
                if (!@mkdir($requestedDirectory, 0o700, true)) {
                    throw new \RuntimeException("cannot create fresh run directory: {$requestedDirectory}");
                }
                $directory = realpath($requestedDirectory) ?: throw new \RuntimeException('cannot resolve run directory');
            } else {
                $directory = $preparedDirectory;
            }
            if ($options->has('daemon')) {
                $detached = true;
                return $this->daemon($directory, $arguments, $timeout);
            }
            if (!mkdir($directory . '/clients', 0o700)) {
                throw new \RuntimeException('cannot create client directory');
            }
            Server::write($directory . '/supervisor.pid', getmypid() . "\n");
            $phpArgs = $startup->render($seed, $directory)['args'];
            $tui = !$json && !$options->has('no-tui') && stream_isatty(STDOUT);
            $monitor = new SoakMonitor($directory, $history, $tui, $json, $options->has('keep-work'));
            $discovery = new ServerDiscovery(sys_get_temp_dir());
            $connection = $this->clientCommand($directory);
            $tag = $discovery->tag($directory);
            $published = false;
            $keepWork = $options->has('keep-work');
            $trace = null;
            $prefix = $options->repeated('server-prefix', splitCommas: false);
            if ($rrBinary) {
                $trace = $directory . '/rr-trace';
                $prefix = [...RrTrace::recordCommand(
                    $rrBinary, $trace, $options->has('rr-chaos'), $rrEnv,
                ), ...$prefix];
            }
            $started = true;
            $server = new Server($directory, $workers, 1, 0, $timeout, !$tui && !$json,
                stopOnWorkerExit: $options->has('stop-on-worker-exit'), corePattern: $core, rrTrace: $trace,
                heal: $heal, threads: $threads, php: $php);
            try {
                $code = $server->run(
                    [], $phpArgs, [...ProcessEnvironment::prefix($env), ...$prefix],
                    function (string $address, string $token) use ($directory, $workers, $threads, $php, $phpArgs, $seed, $monitor, $connection, $discovery, $tag, $tui, $json, $server, $trace, $keepWork, $heal, &$published): bool {
                        if (!$published) {
                            $metadata = json_encode([
                                'address' => $address, 'listen_address' => $server->listenAddress,
                                'token' => $token, 'pid' => getmypid(), 'workers' => $workers,
                                'threads' => $threads, 'php' => $php, 'php_args' => $phpArgs, 'seed' => $seed, 'started' => date(DATE_ATOM),
                                'cache_inspector' => true, 'rr_trace' => $trace, 'keep_work' => $keepWork, 'heal' => $heal,
                            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
                            Server::write($directory . '/connection.json.tmp', $metadata);
                            if (!rename($directory . '/connection.json.tmp', $directory . '/connection.json')) {
                                throw new \RuntimeException('cannot publish server connection');
                            }
                            $discovery->publish($directory);
                            Server::write($directory . '/server.ready', $discovery->id($directory) . "\n");
                            if ($json) {
                                echo json_encode(['type' => 'ready', 'server' => $tag, 'directory' => $directory,
                                    'pid' => getmypid(), 'workers' => $workers, 'threads' => $threads,
                                    'client' => $connection, 'rr_trace' => $trace], JSON_THROW_ON_ERROR) . "\n";
                            } elseif (!$tui) {
                                echo "SAPI ID: {$tag}\nLatest: " . $discovery->latestPath() . "\n";
                                echo "SAPI artifacts: {$directory}\nClient: {$connection}\nStop: kill -TERM " . getmypid() . "\n";
                            }
                            $published = true;
                        }
                        $monitor->render($tag, pool: $server->snapshot());
                        return true;
                    },
                    host: $options->string('host', '127.0.0.1'),
                );
            } finally {
                try {
                    $monitor->render($tag, true, $server->snapshot());
                } finally {
                    $monitor->stop();
                }
            }
            $this->finish($directory, $code, $server, $json);
            return $code;
        } catch (\Throwable $error) {
            fwrite(STDERR, 'sapi: ' . $error->getMessage() . "\n");
            $code = $started ? ExitCode::FAILURE : ExitCode::STARTUP;
            if (!$detached && $directory !== null && !is_file($directory . '/exit.json')) {
                $this->finish($directory, $code, $server, $json, $error->getMessage());
            }
            return $code;
        }
    }

    private function finish(string $directory, int $code, ?Server $server, bool $json, ?string $error = null): void
    {
        $report = ['exit' => $code, 'stopped' => date(DATE_ATOM), 'error' => $error] + ($server?->report() ?? []);
        Server::write($directory . '/exit.json', json_encode($report,
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT) . "\n");
        $guidance = "Diagnostics retained in {$directory}\n"
            . "  Exit report (reason and worker states): {$directory}/exit.json\n"
            . "  Process history (exits and cleanup signals): {$directory}/processes.jsonl\n"
            . "  Full PHP stderr: {$directory}/server.stderr.log\n"
            . "  Full PHP stdout: {$directory}/server.stdout.log\n"
            . "  Request history (recent; full with --keep-work): {$directory}/requests.jsonl\n"
            . "  Failed request history (when failures occurred): {$directory}/request-failures.jsonl\n";
        if (($report['rr_trace'] ?? null) !== null) {
            $guidance .= '  rr record directory: ' . $report['rr_trace'] . "\n";
            $guidance .= ($report['rr_problem'] ?? null) !== null
                ? '  rr recording problem: ' . $report['rr_problem'] . "\n"
                : '  Replay: ' . ReproStore::formatCommand(['rr', 'replay', $report['rr_trace']]) . "\n";
        }
        foreach ($report['cores'] ?? [] as $core) {
            $guidance .= '  Core dump: ' . $core . "\n";
            $guidance .= '  Full backtrace: ' . CoreBacktrace::path($core) . "\n";
        }
        if ($json) {
            echo json_encode(['type' => 'exit', 'directory' => $directory] + $report,
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            fwrite(STDERR, $guidance);
            return;
        }
        $reason = $error ?? $report['pool']['reason'] ?? 'server did not start';
        fwrite(STDERR, "SAPI stopped: exit {$code}; {$reason}\n");
        $before = $report['before_shutdown'] ?? null;
        if ($before !== null) {
            fwrite(STDERR, sprintf("Before cleanup: workers %d/%d; parent %s\n", $before['workers_alive'],
                $before['workers_expected'], $before['parent_alive'] ? 'up' : 'down'));
        }
        foreach ($report['pool']['processes'] ?? [] as $process) {
            fwrite(STDERR, sprintf("  %s PID %d: %s, exit=%s signal=%s wait=%s core=%s [%s; %s]\n",
                $process['role'], $process['pid'], $process['state'],
                json_encode($process['exit_code']), json_encode($process['signal']), json_encode($process['wait_status']),
                json_encode($process['core_dumped']), $process['phase'], $process['source']));
        }
        if ($code !== 0 && !in_array($code, [128 + SIGINT, 128 + SIGTERM], true) && ($report['stderr_tail'] ?? '') !== '') {
            fwrite(STDERR, "Last server stderr (up to 8 KiB):\n" . $report['stderr_tail'] . "\n");
        }
        fwrite(STDERR, $guidance);
    }

    /** @param list<string> $arguments */
    private function daemon(string $directory, array $arguments, float $timeout): int
    {
        $json = in_array('--json', $arguments, true);
        // Re-exec with file descriptors redirected before creating the server process group.
        $source = 'require $argv[1]; exit((new \\Mgrunder\\RedisClientTester\\Cli\\SapiSoakApplication($argv[1]))->run(array_slice($argv, 3), $argv[2]));';
        $args = array_values(array_filter($arguments, static fn (string $arg): bool => $arg !== '--daemon'));
        $process = proc_open(['/usr/bin/setsid', '--fork', PHP_BINARY, '-r', $source,
            $this->autoload, $directory, 'serve', ...$args, '--no-tui'], [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $directory . '/supervisor.log', 'a'],
                2 => ['file', $directory . ($json ? '/supervisor.stderr.log' : '/supervisor.log'), 'a'],
            ], $pipes);
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new \RuntimeException('cannot detach server supervisor');
        }
        $deadline = microtime(true) + $timeout + 5;
        do {
            clearstatcache();
            if (is_file($directory . '/exit.json')) {
                throw new \RuntimeException("daemon startup failed; see {$directory}/supervisor.log");
            }
            if (is_file($directory . '/server.ready')) {
                $pid = trim((string) file_get_contents($directory . '/supervisor.pid'));
                $discovery = new ServerDiscovery(sys_get_temp_dir());
                if ($json) {
                    echo json_encode(['type' => 'daemon', 'server' => $discovery->tag($directory), 'pid' => (int) $pid,
                        'directory' => $directory, 'log' => $directory . '/supervisor.log',
                        'client' => $this->clientCommand($directory)], JSON_THROW_ON_ERROR) . "\n";
                } else {
                    echo "SAPI ID: " . $discovery->tag($directory) . "\nLatest: " . $discovery->latestPath() . "\n";
                    echo "SAPI daemon PID: {$pid}\nArtifacts and log: {$directory}\nClient: " . $this->clientCommand($directory) . "\nStop: kill -TERM {$pid}\n";
                }
                return 0;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        $pid = @file_get_contents($directory . '/supervisor.pid');
        if ($pid !== false && ctype_digit(trim($pid))) {
            posix_kill((int) $pid, SIGTERM);
        }
        throw new \RuntimeException("daemon readiness timed out; see {$directory}/supervisor.log");
    }

    private function clientCommand(string $directory): string
    {
        return ReproStore::formatCommand([PHP_BINARY, dirname(__DIR__, 2) . '/bin/sapi',
            'client', '--server=' . (new ServerDiscovery(sys_get_temp_dir()))->tag($directory), '--']) . ' [workload options]';
    }

    /** @param list<string> $arguments */
    private function inspect(string $mode, array $arguments): int
    {
        if ($mode === 'info' && isset($arguments[0]) && !str_starts_with($arguments[0], '--')) {
            $arguments[0] = '--server=' . $arguments[0];
        }
        $options = Options::parse($arguments, $mode === 'info' ? ['server', 'directory'] : [],
            $mode === 'info' ? ['help', 'cache'] : ['help']);
        if ($options->has('help')) {
            echo self::HELP;
            return 0;
        }
        Server::assertSupported();
        if ($options->has('directory') && $options->has('server')) {
            throw new \InvalidArgumentException('use either --directory or --server');
        }
        $discovery = new ServerDiscovery(sys_get_temp_dir());
        $directories = $mode === 'list' ? $discovery->directories() : [
            $options->nullableString('directory') ?? $discovery->resolve($options->nullableString('server')),
        ];
        $count = 0;
        foreach ($directories as $selected) {
            try {
                $directory = realpath($selected);
                $json = $directory === false ? false : @file_get_contents($directory . '/connection.json', length: 65536);
                $metadata = $json === false ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                if ($directory === false || !is_array($metadata) || !is_int($metadata['pid'] ?? null)
                    || !is_string($metadata['address'] ?? null)) {
                    throw new \RuntimeException('missing or invalid server metadata: ' . $selected);
                }
            } catch (\RuntimeException|\JsonException $error) {
                if ($mode === 'info') {
                    throw $error;
                }
                continue;
            }
            $running = $discovery->isRunning($directory, $metadata['pid']);
            $listenAddress = $metadata['listen_address'] ?? $metadata['address'];
            $browserAddress = $metadata['address'];
            if (is_string($listenAddress) && $listenAddress !== $browserAddress
                && ($hostname = gethostname()) !== false) {
                $browserAddress = $hostname . ':' . parse_url('http://' . $browserAddress, PHP_URL_PORT);
            }
            if ($options->has('cache')) {
                if (!$running || ($metadata['cache_inspector'] ?? false) !== true
                    || !is_string($metadata['token'] ?? null)) {
                    throw new \RuntimeException('start a new sapi serve run to inspect its Relay cache');
                }
                echo 'http://' . $browserAddress . '/relay-cache/#'
                    . RelayCacheInspector::credential($metadata['token']) . "\n";
                return 0;
            }
            if ($mode === 'list' && !$running) {
                continue;
            }
            $count++;
            echo 'Server: ' . $discovery->tag($directory) . ' (' . ($running ? 'running' : 'stopped') . ")\n";
            echo 'ID: ' . $discovery->id($directory) . "\nDirectory: {$directory}\n";
            echo 'Address: http://' . $browserAddress . "\nPID: " . $metadata['pid'] . "\n";
            if (is_string($listenAddress) && $listenAddress !== $browserAddress) {
                echo 'Listening on: ' . $listenAddress . "\n";
            }
            foreach (['started' => 'Started', 'workers' => 'Workers', 'threads' => 'Additional threads per process', 'php' => 'PHP', 'php_args' => 'PHP arguments', 'seed' => 'Startup seed', 'keep_work' => 'Keep successful requests', 'heal' => 'Heal workers'] as $key => $label) {
                echo $label . ': ' . json_encode($metadata[$key] ?? null, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            }
            if (is_string($metadata['rr_trace'] ?? null)) {
                echo 'rr record directory: ' . $metadata['rr_trace'] . "\n";
                echo 'rr recording: ' . ($running ? 'recording' : (RrTrace::fatalError($directory . '/server.stderr.log')
                    ?? RrTrace::problem($metadata['rr_trace']) ?? 'complete')) . "\n";
            }
            echo "Core dumps: {$directory}/cores (when collected)\n";
            echo "Logs: {$directory}/server.stdout.log, {$directory}/server.stderr.log\n";
            echo "Requests: {$directory}/requests.jsonl\nFailed requests: {$directory}/request-failures.jsonl\nProcesses: {$directory}/processes.jsonl\nExit report: {$directory}/exit.json\n";
            if (is_file($directory . '/supervisor.log')) {
                echo "Supervisor log: {$directory}/supervisor.log\n";
            }
            if (is_file($directory . '/supervisor.stderr.log')) {
                echo "Supervisor errors: {$directory}/supervisor.stderr.log\n";
            }
            echo 'Client: ' . $this->clientCommand($directory) . "\n";
            if ($running) {
                if (($metadata['cache_inspector'] ?? false) === true) {
                    echo 'Relay cache: bin/sapi info ' . $discovery->tag($directory) . " --cache\n";
                }
                echo 'Stop: kill -TERM ' . $metadata['pid'] . "\n";
            }
            echo "\n";
        }
        if ($count === 0) {
            echo "No running SAPI servers found for this user in " . sys_get_temp_dir() . ".\n";
        }
        return 0;
    }

    /** @param list<string> $arguments */
    private function client(array $arguments): int
    {
        $separator = array_search('--', $arguments, true);
        $options = Options::parse($separator === false ? $arguments : array_slice($arguments, 0, $separator),
            self::CLIENT_VALUES, self::CLIENT_FLAGS);
        if ($options->has('help')) {
            echo self::HELP;
            return 0;
        }
        if ($options->has('directory') && $options->has('server')) {
            throw new \InvalidArgumentException('use either --directory or --server');
        }
        Server::assertSupported();
        $workload = $separator === false ? [] : array_slice($arguments, $separator + 1);
        $fuzzer = Application::parseOptions($workload);
        $configuredPort = $fuzzer->string('port', '6379');
        $ports = [];
        if (str_contains($configuredPort, ',')) {
            foreach (explode(',', $configuredPort) as $port) {
                $value = filter_var(trim($port), FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1, 'max_range' => 65535]]);
                if ($value === false) {
                    throw new \InvalidArgumentException('--port must list integers between 1 and 65535');
                }
                $ports[] = $value;
            }
        }
        foreach (['forks', 'script-log', 'help'] as $name) {
            if ($fuzzer->has($name)) {
                throw new \InvalidArgumentException("--{$name} is managed by the SAPI client or unavailable in HTTP requests");
            }
        }
        $requests = $options->integer('requests', 0);
        $jobs = $options->string('jobs', '1');
        if (preg_match('/\A([1-9][0-9]*)(?:-([1-9][0-9]*))?\z/', $jobs, $bounds) !== 1
            || (int) $bounds[1] > 128 || (int) ($bounds[2] ?? $bounds[1]) > 128
            || (int) $bounds[1] > (int) ($bounds[2] ?? $bounds[1])) {
            throw new \InvalidArgumentException('--jobs must be N or MIN-MAX with 1 <= MIN <= MAX <= 128');
        }
        $minJobs = (int) $bounds[1];
        $maxJobs = (int) ($bounds[2] ?? $bounds[1]);
        $idle = $options->integer('idle-ms', 100);
        $timeout = $options->number('request-timeout', 30);
        $seed = $fuzzer->optionalInteger('seed') ?? random_int(0, mt_getrandmax());
        if ($requests < 0 || $idle < 0 || $idle > 60000 || $seed < 0 || $seed > mt_getrandmax()
            || !is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('require requests >= 0, idle-ms 0..60000, seed 0..2147483647 and positive finite request-timeout');
        }
        $selected = $options->nullableString('directory')
            ?? (new ServerDiscovery(sys_get_temp_dir()))->resolve($options->nullableString('server'));
        $directory = realpath($selected);
        if ($directory === false || !is_dir($directory . '/clients') || is_file($directory . '/exit.json')) {
            throw new \InvalidArgumentException("SAPI server directory is unavailable or stopped: {$selected}; start serve or select another --server/--directory");
        }
        $json = @file_get_contents($directory . '/connection.json');
        $connection = $json === false ? null : json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($connection) || !is_string($connection['address'] ?? null) || !is_string($connection['token'] ?? null)) {
            throw new \InvalidArgumentException('missing or invalid server connection.json');
        }
        $keepWork = $options->has('keep-work') || ($connection['keep_work'] ?? false) === true;
        $stopOnTimeout = $options->has('stop-on-timeout');
        $http = new Request($connection['address'], $connection['token'], $timeout);
        $client = 'client-' . bin2hex(random_bytes(8));
        $clientDirectory = $directory . '/clients/' . $client;
        if (!mkdir($clientDirectory, 0o700)) {
            throw new \RuntimeException('cannot claim client directory');
        }
        Server::write($clientDirectory . '/workload.json', json_encode([
            'seed' => $seed, 'arguments' => $workload, 'requests' => $requests, 'idle_ms' => $idle,
            'request_timeout' => $timeout, 'started' => date(DATE_ATOM), 'keep_work' => $keepWork,
            'jobs' => $options->has('jobs') ? $jobs : null,
            'continue_on_failure' => $options->has('continue-on-failure'),
            'stop_on_timeout' => $stopOnTimeout,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        fwrite(STDERR, "SAPI client artifacts: {$clientDirectory}\nSeed: {$seed}\n");
        $monitor = !$options->has('no-tui') && stream_isatty(STDOUT)
            ? new ClientMonitor((new ServerDiscovery(sys_get_temp_dir()))->tag($directory), $seed, $requests, $jobs)
            : null;
        $targetJobs = $minJobs;
        $stopped = 0;
        $previousAsync = pcntl_async_signals(true);
        $handlers = [];
        foreach ([SIGINT, SIGTERM] as $signal) {
            $handlers[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static function (int $signal) use (&$stopped): void { $stopped = $signal; });
        }
        $signal = static function () use (&$stopped, $monitor, &$targetJobs): int {
            if ($stopped === 0) {
                $monitor?->render($targetJobs);
            }
            return $stopped;
        };
        $code = 0;
        $failures = 0;
        $emptyRequests = 0;
        $emptyByPort = [];
        $timeouts = 0;
        /** @var array<int, array{exchange: \Generator<int, resource, void, int>, path: string, port: string}> $active */
        $active = [];
        try {
            $code = $http->run('ready', $clientDirectory . '/ready.http', $signal, false);
            if ($code !== 0) {
                return $code;
            }
            if (!$keepWork && !unlink($clientDirectory . '/ready.http')) {
                throw new \RuntimeException('cannot remove readiness response');
            }
            $random = new Randomizer(new Mt19937($seed));
            $index = $completed = 0;
            while ($active !== [] || $requests === 0 || $index < $requests) {
                if ($stopped !== 0) {
                    return $code = 128 + $stopped;
                }
                while (count($active) < $targetJobs && ($requests === 0 || $index < $requests) && $signal() === 0) {
                    $requestSeed = $index === 0 ? $seed : $random->getInt(0, mt_getrandmax());
                    $bucket = (string) intdiv($index, 1000);
                    $target = $clientDirectory . '/' . $bucket;
                    if (!is_dir($target) && !mkdir($target, 0o700)) {
                        throw new \RuntimeException('cannot create request directory');
                    }
                    $name = sprintf('request-%08d-seed-%d', $index + 1, $requestSeed);
                    $path = 'clients/' . $client . '/' . $bucket . '/' . $name . '.php';
                    $requestWorkload = $workload;
                    $port = $configuredPort;
                    if ($ports !== []) {
                        $port = (string) $ports[$index % count($ports)];
                        $requestWorkload[] = '--port=' . $port;
                    }
                    if (is_file($directory . '/relay-keys.request')) {
                        $requestWorkload[] = '--hook=' . __DIR__ . '/../Sapi/capture-relay-keys.php';
                    }
                    $source = RequestScript::source($this->autoload, [...$requestWorkload, '--persistent', '--seed=' . $requestSeed], $name);
                    Server::write($target . '/' . $name . '.tmp', $source);
                    if (!rename($target . '/' . $name . '.tmp', $directory . '/' . $path)) {
                        throw new \RuntimeException('cannot publish request script');
                    }
                    if ($monitor === null) {
                        echo "Request " . ($index + 1) . " seed={$requestSeed} path={$path} jobs={$targetJobs}\n";
                    }
                    $monitor?->started($index + 1, $requestSeed, $path);
                    $active[++$index] = ['exchange' => $http->exchange(
                        $path, $directory . '/' . $path . '.http', $signal,
                        $monitor === null, returnTimeout: true,
                    ), 'path' => $path, 'port' => $port];
                    $active[$index]['exchange']->current();
                }
                if ($signal() !== 0) {
                    return $code = 128 + $signal();
                }
                // A request that expired during connect is already complete.
                if (array_all($active, static fn (array $request) => $request['exchange']->valid())) {
                    $read = array_map(static fn (array $request) => $request['exchange']->current(), $active);
                    $write = $except = [];
                    @stream_select($read, $write, $except, 0, 20000);
                }
                foreach ($active as $number => $request) {
                    $request['exchange']->next();
                    if ($request['exchange']->valid()) {
                        continue;
                    }
                    $code = $request['exchange']->getReturn();
                    $path = $request['path'];
                    $port = $request['port'];
                    $script = $directory . '/' . $path;
                    $empty = false;
                    if ($code === 0 || $code === ExitCode::FAILURE) {
                        // A healthy port must not mask a failing cluster probe.
                        $empty = !RequestScript::confirmedWork($script, $code);
                        if ($empty) {
                            $emptyRequests++;
                            $emptyByPort[$port] = ($emptyByPort[$port] ?? 0) + 1;
                        } else {
                            $emptyByPort[$port] = 0;
                        }
                    }
                    $monitor?->completed($number, $code, $empty);
                    if ($monitor === null) {
                        echo "Completed request {$number} exit={$code} path={$path}\n";
                    }
                    if ($code === ExitCode::TIMEOUT) {
                        $timeouts++;
                        if ($monitor === null) {
                            fwrite(STDERR, "Request {$number} timed out; partial response retained: {$directory}/{$path}.http\n");
                        }
                        if ($stopOnTimeout) {
                            return $code;
                        }
                    } elseif ($code === ExitCode::FAILURE || $empty) {
                        $failures++;
                        if ($empty && $emptyByPort[$port] >= self::MAX_EMPTY_REQUESTS) {
                            throw new \RuntimeException(
                                "{$emptyByPort[$port]} consecutive requests on port {$port} ran no workload commands; "
                                . "see {$script}.http and {$directory}/server.stderr.log"
                            );
                        }
                        if (!$empty && !$options->has('continue-on-failure')) {
                            return $code;
                        }
                        if ($monitor === null) {
                            $reason = $empty ? "ran no workload commands on port {$port}" : 'failed';
                            fwrite(STDERR, "Request {$number} {$reason}; continuing; artifacts retained: {$script}\n");
                        }
                    } elseif ($code !== 0) {
                        return $code;
                    } elseif (!$keepWork) {
                        RequestScript::discard($script);
                        @rmdir(dirname($script));
                    }
                    unset($active[$number]);
                    $completed++;
                    if ($minJobs !== $maxJobs) {
                        $span = $maxJobs - $minJobs;
                        $phase = $completed % (2 * $span);
                        $targetJobs = $minJobs + min($phase, 2 * $span - $phase);
                    }
                    if (!$options->has('jobs')) {
                        $until = microtime(true) + $idle / 1000;
                        while ($signal() === 0 && microtime(true) < $until) {
                            usleep(10000);
                        }
                    }
                    // Refill after each completion, without waiting for slower peers.
                    break;
                }
                unset($request);
            }
            return $code = $signal() === 0 ? ($failures > 0 ? ExitCode::FAILURE : 0) : 128 + $signal();
        } catch (\Throwable $error) {
            $code = $error->getCode() === ExitCode::TIMEOUT ? ExitCode::TIMEOUT : ExitCode::FAILURE;
            $monitor?->stop();
            fwrite(STDERR, $error->getMessage() . "\n");
            return $code;
        } finally {
            $monitor?->stop();
            unset($request);
            $active = [];
            foreach ($handlers as $signalNumber => $handler) {
                pcntl_signal($signalNumber, $handler);
            }
            pcntl_async_signals($previousAsync);
            Server::write($clientDirectory . '/exit.json', json_encode([
                'exit' => $code, 'timeouts' => $timeouts, 'failures' => $failures,
                'empty_requests' => $emptyRequests, 'stopped' => date(DATE_ATOM),
            ], JSON_THROW_ON_ERROR) . "\n");
            $clean = $code === 0 && !$keepWork && $timeouts === 0;
            if ($clean) {
                Fs::removeTree($clientDirectory);
            }
            if ($monitor !== null) {
                fwrite(STDERR, "SAPI client exit={$code} seed={$seed} timeouts={$timeouts}"
                    . " failures={$failures} empty_requests={$emptyRequests}\n"
                    . ($clean ? 'Successful client artifacts cleaned: ' : 'Client artifacts retained: ')
                    . $clientDirectory . "\n");
            }
        }
    }

    private const HELP = <<<'HELP'
sapi - long-lived PHP server and continuous request clients

Usage:
  sapi serve [server options]
  sapi client [client options] [-- workload options]
  sapi info [ID | --server ID | --directory PATH] [--cache]
  sapi list

Server options:
  --host HOST           HTTP bind hostname or local IP (default: 127.0.0.1)
  --workers N           Forked PHP workers, 0 or 2..128 (4; PHP also serves in parent)
  --threads N           PHP_CLI_SERVER_THREADS, 2..128 additional threads per process
                        Requires a patched ZTS server PHP; incompatible with --heal
  --php PATH            Server PHP executable (default: current PHP binary)
  --config FILE         YAML file with a serve mapping
  --directory PATH      Fresh private run directory (default: new temp directory)
  --php-arg ARG         Repeatable PHP startup token, e.g. -drelay.maxmemory=128m
  --php-ini FILE        Server PHP ini file
  --server-prefix ARG   Repeatable wrapper token, e.g. valgrind
  --rr                  Record the PHP server process tree in DIRECTORY/rr-trace
  --rr-chaos            Enable rr chaos scheduling (implies --rr)
  --env NAME=VALUE      Set a child environment variable (repeatable)
  --rr-env NAME=VALUE   Set a recorded process variable (repeatable, implies --rr)
  --seed N              Seed for server startup templates (0)
  --request-timeout N   Readiness/healing/shutdown deadline in seconds (30)
  --history N           Recent completed requests in the TUI, 1..1000 (10)
  --no-tui              Plain events and periodic uptime/request totals
  --daemon              Detach; write events and totals to supervisor.log
  --json                JSON Lines: ready/request/status/exit events, no TUI
  --stop-on-worker-exit  Stop the remaining pool on the first worker exit (off)
  --heal                Replace exited workers by forking a surviving server (off)
  --keep-work           Retain successful client artifacts and full request journal

Client options (before --):
  --config FILE         YAML file with client and workload mappings
  --directory PATH      Explicit server directory (mutually exclusive with --server)
  --server ID           Short tag or full server ID; default: latest ready server
  --requests N          Request limit, 0 runs until interrupted (0)
  --jobs N|MIN-MAX      Continuous in-flight requests, bounds 1..128 (off)
  --continue-on-failure Continue after confirmed workload failures; retain evidence
  --stop-on-timeout     Exit 124 on the first workload HTTP timeout
  --no-tui              Print full responses and request events instead of the TUI
  --keep-work           Retain successful requests (also inherited from serve)
  --idle-ms N           Delay between requests without --jobs, 0..60000 (100)
  --request-timeout N   Wall-clock deadline per HTTP request in seconds (30)
  --help                Show this help (also available on serve)

The TUI shows a 12-character server tag. info defaults to latest and prints
full paths, startup settings, logs and a client command; list shows all running
servers for this user/temp directory. info --cache prints the private browser
link for Relay stats, endpoint counters, key leases and heap allocations.

Serve publishes path pointers in the temp directory as rct-sapi-UID-HASH and
rct-sapi-UID-latest (normally /tmp). Clients without a selector use latest.
Pointers remain after shutdown; stale servers fail rather than silently switching.
Server and client must use the same user and temp directory.

All normal workload filters, flags, weights, clients, TLS, hooks, serializers,
cluster and invocation settings follow --. --steps/--seconds apply per request.
--port=6379,8000 cycles Redis targets per request; --pick-client selects topology.
Each request records its concrete port. A single --port still pins one target.
--seed must be 0..2147483647; later request seeds are derived deterministically.
Persistent connections are enabled. --forks, --script-log and --help are reserved.
Without --jobs, requests run sequentially with --idle-ms pauses. --jobs=4 keeps
four requests in flight, refilling as each finishes. --jobs=1-4 starts at one
and cycles targets 1,2,3,4,3,2,1,... after each completion. Shrinking lets requests
finish; it never cancels them. --jobs bypasses --idle-ms. A finite --requests
limit is shared across all jobs; the final requests drain below the minimum.
Targets and request seeds are deterministic; completion order and timing are not.
Each client gets an isolated directory. On a terminal, a dashboard shows totals,
jobs, seeds, running requests and the ten most recent completions. --no-tui or
redirected stdout prints full responses on completion with request events.
No HTTP client extension is required.
Workload HTTP timeouts retain the partial response and free the slot for another
request. A finite run with only successes and timeouts exits 0. --stop-on-timeout
exits 124 on the first timeout. A readiness timeout always stops the client.
Confirmed requests with no logged calls count as failures. The client continues
until three consecutive completed requests on the same port have run no calls.
--continue-on-failure also keeps sending after exit 1 with logged calls.
Failed requests are retained. Finite runs exit 1 after any failure. Startup
errors, incomplete replies and unconfirmed PHP shutdowns always stop the client.
Restart serve after upgrading so its router confirms failed request completion.
The server remains available after worker exits while the PHP parent is alive.

Linux /proc, setsid, pcntl and posix are required. HTTP defaults to 127.0.0.1
on an automatic port. Use --host or serve.host for access on a trusted LAN.
Workloads and cache inspection use separate credentials. Keep the listener private.
Ctrl+C or SIGTERM stops the server and its workers; use the printed PID for a daemon.
The PHP pool receives SIGINT for normal teardown, then SIGKILL after --request-timeout.
Stopping a client does not cancel PHP already running on the server.
The header counts live forked workers separately from the serving parent. With
server-prefix wrappers, worker counts include other tracked descendants.
Worker exits are recorded without stopping or restarting the remaining pool.
With --heal, authenticated fork requests restore the configured worker count;
the server PHP must provide pcntl_fork. Failed attempts are retained and retried.
Healing cannot be combined with --stop-on-worker-exit and cannot revive the parent.
Use --stop-on-worker-exit to stop on the first worker exit, including exit code 0.
Parent exit always stops the supervisor and remaining workers. processes.jsonl
records observations and requested cleanup signals. exit.json retains the first
reason, before/after worker states and the last 8 KiB of server stderr. Unknown
exit statuses stay null; a missing/reaped process is not labelled a crash.
A final report is printed after leaving the TUI. --json writes it as an exit event.
On exit, stderr explains where to find the retained reports and full server logs.
--rr requires rr on PATH. Exit reports and info include the rr record directory
and recording problems, if any. Shutdown lets rr finalise before killing it.
File core_pattern must contain %p (e.g. /tmp/core.%e.%p.%t). Worker dumps are
copied into cores/PID/ without removing originals; piped handlers cannot be
collected. Core capture events and errors appear in processes.jsonl.
Captured cores get backtrace.<core filename>.txt using gdb from PATH (all threads
and locals). Gdb runs in the background with a 120-second deadline; shutdown
waits for pending reports. Missing gdb or failures leave diagnostic reports.

Successful requests discard their scripts, .calls.php logs, .http responses and
replay markers after HTTP completion. Failed, timed-out and interrupted requests
remain intact. Clients remove their directory when every request succeeded.
--keep-work (on serve or client) retains every request for diagnosing delayed/idle defects.
The default request journal is compacted after consumption at 1 MiB; failed
completion events are also retained in request-failures.jsonl. --keep-work on
serve disables compaction. Server logs, daemon/JSON output, rr traces and failure
artifacts still grow; use disk-backed --directory storage for long recordings.
No existing run directories or captured failures are swept automatically.

HELP;
}
