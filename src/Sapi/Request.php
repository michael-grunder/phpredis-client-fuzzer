<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Sapi;

use Mgrunder\RedisClientTester\Cli\ExitCode;

/** Bounded-memory HTTP capture with a wall-clock deadline, including partial replies. */
final class Request
{
    public function __construct(
        private readonly string $address,
        private readonly string $token,
        private readonly float $timeout,
    ) {
        if (preg_match('/\A(\[[a-f0-9:.]+\]|[0-9.]+):([0-9]+)\z/i', $address, $match) !== 1
            || (int) $match[2] < 1 || (int) $match[2] > 65535
            || !self::localIp(trim($match[1], '[]'))
            || preg_match('/\A[a-f0-9]{64}\z/', $token) !== 1
            || !is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('invalid local SAPI connection or timeout');
        }
    }

    private static function localIp(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (str_starts_with($host, '127.') || $host === '::1') {
            return true;
        }
        // Connection metadata may only direct the workload credential to this host.
        foreach (net_get_interfaces() ?: [] as $interface) {
            if (is_array($interface) && is_array($interface['unicast'] ?? null)
                && in_array($host, array_column($interface['unicast'], 'address'), true)) {
                return true;
            }
        }
        return false;
    }

    /** @param (\Closure(): int) $signal */
    public function run(string $path, string $capture, \Closure $signal, bool $output = true): int
    {
        $exchange = $this->exchange($path, $capture, $signal, $output);
        foreach ($exchange as $socket) {
            $read = [$socket];
            $write = $except = [];
            @stream_select($read, $write, $except, 0, 20000);
        }
        return $exchange->getReturn();
    }

    /**
     * Resume when readable, or every 20 ms to check deadlines and signals.
     * Releasing the generator closes the connection and retains partial capture.
     * @param (\Closure(): int) $signal
     * @return \Generator<int, resource, void, int>
     */
    public function exchange(
        string $path,
        string $capture,
        \Closure $signal,
        bool $output = true,
        bool $returnTimeout = false,
    ): \Generator {
        if (preg_match('~\A[a-zA-Z0-9/_.-]+\z~', $path) !== 1) {
            throw new \InvalidArgumentException('invalid request path');
        }
        $response = fopen($capture, 'x+');
        if ($response === false) {
            throw new \RuntimeException("cannot create response capture: {$capture}");
        }
        $socket = null;
        $deadline = microtime(true) + $this->timeout;
        try {
            $socket = @stream_socket_client('tcp://' . $this->address, $errno, $error, min(1.0, $this->timeout));
            if ($socket === false) {
                // The Linux SAPI runner also works without ext-sockets.
                if ($returnTimeout && $errno === (defined('SOCKET_ETIMEDOUT') ? SOCKET_ETIMEDOUT : 110)) {
                    return ExitCode::TIMEOUT;
                }
                throw new \RuntimeException("HTTP connection failed for {$path}: {$error}");
            }
            stream_set_blocking($socket, false);
            $request = "GET /{$path} HTTP/1.0\r\nHost: {$this->address}\r\nX-Fuzzer-Token: {$this->token}\r\nConnection: close\r\n\r\n";
            if (fwrite($socket, $request) !== strlen($request)) {
                throw new \RuntimeException('cannot send complete HTTP request: ' . $path);
            }
            while (!feof($socket)) {
                if (($received = $signal()) !== 0) {
                    return 128 + $received;
                }
                if (microtime(true) >= $deadline) {
                    if ($returnTimeout) {
                        return ExitCode::TIMEOUT;
                    }
                    throw new \RuntimeException('HTTP request timed out; partial response retained: ' . $capture, ExitCode::TIMEOUT);
                }
                yield $socket;
                if (stream_copy_to_stream($socket, $response, 65536) === false) {
                    throw new \RuntimeException('cannot capture HTTP response: ' . $capture);
                }
            }
            rewind($response);
            $headers = '';
            while (($line = fgets($response, 8192)) !== false && $line !== "\r\n") {
                $headers .= $line;
                if (strlen($headers) > 65536) {
                    throw new \RuntimeException('oversized HTTP headers: ' . $capture);
                }
            }
            if ($output) {
                fpassthru($response);
                echo "\n";
            }
            if ($line !== "\r\n"
                || preg_match('~\AHTTP/1\.[01] 200 ~', $headers) !== 1
                || !str_contains($headers, 'X-Fuzzer-Run: ' . $this->token . "\r\n")
                || preg_match('/^X-Fuzzer-Exit: (0|1|78)\r$/m', $headers, $match) !== 1) {
                throw new \RuntimeException('incomplete, foreign or failed HTTP response; see ' . $capture);
            }
            return (int) $match[1];
        } finally {
            if (is_resource($socket)) {
                fclose($socket);
            }
            fclose($response);
        }
    }
}
