<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Sapi;

use Relay\Relay;

/** The serve router loads this file directly, before workload authentication. */
final class RelayCacheInspector
{
    public const int ROW_LIMIT = 500;

    public static function credential(string $workloadToken): string
    {
        return hash_hmac('sha256', 'relay-cache-inspection', $workloadToken);
    }

    public static function serve(string $directory, string $credential): void
    {
        $path = $_SERVER['REQUEST_URI'] ?? '';
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        if ($path === '/relay-cache/' && $method === 'GET') {
            header("Content-Security-Policy: default-src 'none'; script-src 'unsafe-inline'; "
                . "style-src 'unsafe-inline'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'");
            header('Content-Type: text/html; charset=utf-8');
            readfile(dirname(__DIR__, 2) . '/resources/relay-cache.html');
            return;
        }
        header('Content-Type: application/json; charset=utf-8');
        if (($_SERVER['HTTP_X_RELAY_INSPECTOR'] ?? '') !== $credential) {
            http_response_code(403);
            echo '{"error":"Open the private link from bin/sapi info --cache."}';
            return;
        }
        if (!in_array($path, ['/relay-cache/stats', '/relay-cache/heap',
            '/relay-cache/leases', '/relay-cache/keys'], true)
            || ($method !== 'GET' && !($path === '/relay-cache/keys' && $method === 'POST'))) {
            http_response_code(404);
            echo '{"error":"Unknown cache inspection route"}';
            return;
        }
        try {
            if (!class_exists(Relay::class)) {
                throw new \RuntimeException('Relay is not loaded in the serving PHP.');
            }
            if ($path !== '/relay-cache/stats' && Relay::maxMemory() <= 0) {
                throw new \RuntimeException('The Relay shared cache is disabled in the serving PHP.');
            }
            if ($path === '/relay-cache/keys') {
                if (!in_array('_getKeys', get_class_methods(Relay::class), true)) {
                    throw new \RuntimeException('This Relay build does not expose _getKeys().');
                }
                $pending = $directory . '/relay-keys.request';
                if ($method === 'POST' && !touch($pending)) {
                    throw new \RuntimeException('Could not request a key snapshot.');
                }
                if (is_file($pending)) {
                    http_response_code(202);
                    echo '{"pending":true}';
                } elseif (!is_file($directory . '/relay-keys.json')) {
                    echo '{"empty":true}';
                } else {
                    readfile($directory . '/relay-keys.json');
                }
                return;
            }
            $snapshot = match ($path) {
                '/relay-cache/stats' => Relay::stats(),
                '/relay-cache/leases' => self::debugSnapshot('leases'),
                default => self::heap(),
            };
            echo json_encode($snapshot, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            http_response_code(503);
            echo json_encode(['error' => $error->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }

    /** @return array<mixed> */
    private static function debugSnapshot(string $method, int ...$args): array
    {
        if (!method_exists(Relay::class, $method)) {
            throw new \RuntimeException("Relay::{$method}() requires a debug Relay build.");
        }
        $data = (new \ReflectionMethod(Relay::class, $method))->invoke(null, ...$args);
        if (!is_array($data)) {
            throw new \UnexpectedValueException("Relay::{$method}() returned no snapshot.");
        }
        return $data;
    }

    /** @return array<string, mixed> */
    private static function heap(): array
    {
        // Allocation metadata is enough to inspect fragmentation. Skip payload bytes.
        $dump = self::debugSnapshot('_dumpHeap', 0);
        $blocks = $dump['heap'] ?? null;
        $freelist = $dump['freelist'] ?? null;
        if (!is_array($blocks) || !is_array($freelist)) {
            throw new \UnexpectedValueException('Unrecognized Relay heap dump.');
        }
        $allocated = $free = 0;
        $sites = [];
        foreach ($blocks as $block) {
            if (!is_array($block) || !is_int($block['size'] ?? null)
                || !is_bool($block['free'] ?? null)) {
                throw new \UnexpectedValueException('Unrecognized Relay heap block.');
            }
            if ($block['free']) {
                $free += $block['size'];
            } else {
                $allocated += $block['size'];
                if (is_string($block['file'] ?? null) && is_int($block['line'] ?? null)) {
                    $site = $block['file'] . ':' . $block['line'];
                    $sites[$site] ??= ['site' => $site, 'blocks' => 0, 'bytes' => 0];
                    $sites[$site]['blocks']++;
                    $sites[$site]['bytes'] += $block['size'];
                }
            }
        }
        usort($sites, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
        return ['blocks' => count($blocks), 'free_blocks' => count($freelist),
            'allocated_bytes' => $allocated, 'free_bytes' => $free,
            'sites' => array_slice($sites, 0, self::ROW_LIMIT),
            'heap' => array_slice($blocks, 0, self::ROW_LIMIT),
            'freelist' => array_slice($freelist, 0, self::ROW_LIMIT)];
    }
}
