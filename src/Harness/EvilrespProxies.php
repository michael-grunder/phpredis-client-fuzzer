<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Harness;

/** Foreground cluster proxies owned by this harness, indexed by run directory. */
final class EvilrespProxies
{
    /** @var array<string, resource> */
    private array $children = [];

    public function __construct(
        private readonly string $binary,
        private readonly string $upstream,
    ) {
    }

    /** @param (\Closure(): void)|null $heartbeat */
    public function start(string $workDir, ?\Closure $heartbeat): int
    {
        $record = $workDir . '/evilresp-ready.json';
        $argv = [$this->binary, '--proxy', $this->upstream, '--auto-port', '--ready-json'];
        $files = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $record, 'w'],
            2 => ['file', $workDir . '/evilresp.log', 'w'],
        ];
        $env = getenv() + ['TOKIO_WORKER_THREADS' => '1'];

        // A second interrupt can exit immediately. Register ownership first.
        $async = function_exists('pcntl_async_signals') ? pcntl_async_signals(false) : null;
        try {
            $child = proc_open($argv, $files, $pipes, null, $env);
            if (!is_resource($child)) {
                throw new \RuntimeException("cannot launch evilresp: {$this->binary}");
            }
            $this->children[$workDir] = $child;
        } finally {
            if ($async !== null) {
                pcntl_async_signals($async);
            }
        }

        try {
            $deadline = hrtime(true) + 30_000_000_000;
            do {
                $heartbeat?->__invoke();
                $this->check($workDir);
                $line = file_get_contents($record);
                if (is_string($line) && str_ends_with($line, "\n")) {
                    $ready = json_decode($line);
                    if (!$ready instanceof \stdClass || ($ready->version ?? null) !== 1) {
                        throw new \RuntimeException("expected an evilresp v1 ready record: {$record}");
                    }
                    $port = $ready->seed_port ?? null;
                    if (!is_int($port)
                        || $port < 1 || $port > 65535
                        || ($ready->seed ?? null) !== "127.0.0.1:{$port}") {
                        throw new \RuntimeException("invalid evilresp seed endpoint: {$record}");
                    }
                    if (($ready->mode ?? null) !== 'cluster') {
                        throw new \RuntimeException("evilresp did not discover a cluster at {$this->upstream}; see {$record}");
                    }
                    return $port;
                }
                usleep(10_000);
            } while (hrtime(true) < $deadline);
            throw new \RuntimeException("evilresp readiness timed out; see {$workDir}/evilresp.log");
        } catch (\Throwable $error) {
            $this->stop($workDir);
            throw $error;
        }
    }

    public function check(string $workDir): void
    {
        $child = $this->children[$workDir] ?? null;
        if ($child !== null && !proc_get_status($child)['running']) {
            throw new \RuntimeException("evilresp exited; see {$workDir}/evilresp.log");
        }
    }

    public function stop(string $workDir): void
    {
        if (isset($this->children[$workDir])) {
            $child = $this->children[$workDir];
            if (proc_get_status($child)['running']) {
                proc_terminate($child, 9);
            }
            proc_close($child);
            unset($this->children[$workDir]);
        }
    }

    public function cleanup(): void
    {
        foreach (array_keys($this->children) as $workDir) {
            $this->stop($workDir);
        }
    }
}
