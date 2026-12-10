<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Sapi;

use Relay\Cluster;
use Relay\Relay;

final class RelayKeySnapshot
{
    public static function capture(string $directory, Relay|Cluster $client): void
    {
        $pending = $directory . '/relay-keys.request';
        // Another workload may already be collecting the same browser request.
        $lock = @fopen($pending, 'r');
        if ($lock === false) {
            return;
        }
        try {
            clearstatcache(true, $pending);
            if (!flock($lock, LOCK_EX | LOCK_NB) || !is_file($pending)
                || fileinode($pending) !== (fstat($lock)['ino'] ?? null)) {
                return;
            }
            try {
                $dump = $client->_getKeys();
                if (!is_array($dump)) {
                    throw new \RuntimeException('Relay returned no key snapshot for this client.');
                }
                $groups = $client instanceof Cluster ? $dump : [(string) $client->endpointId() => $dump];
                $data = self::summarize($groups) + [
                    'client' => $client::class, 'endpoints' => array_keys($groups),
                    'database' => $client instanceof Cluster ? 0 : $client->getDbNum(),
                    'captured' => gmdate(DATE_ATOM), 'pid' => getmypid(),
                ];
            } catch (\Throwable $error) {
                $data = ['error' => $error->getMessage()];
            }
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            $target = $directory . '/relay-keys.json';
            if (file_put_contents($target . '.tmp', $json) === strlen($json)
                && rename($target . '.tmp', $target)) {
                unlink($pending);
            }
        } finally {
            fclose($lock);
        }
    }

    /**
     * @param array<mixed> $groups Keys grouped by Relay endpoint.
     * @return array<string, mixed>
     */
    public static function summarize(array $groups): array
    {
        $rows = [];
        $current = $stale = $bytes = 0;
        foreach ($groups as $endpoint => $keys) {
            if (!is_array($keys)) {
                throw new \UnexpectedValueException('Unrecognized Relay endpoint key list.');
            }
            foreach ($keys as $key => $entry) {
                // Older builds kept a list of physical entries for each key.
                $entries = is_array($entry) && array_is_list($entry) ? $entry : [$entry];
                foreach ($entries as $record) {
                    $lease = is_array($record) ? ($record['lease'] ?? null) : null;
                    if (!is_array($record) || !is_int($record['size'] ?? null)
                        || !is_string($record['type'] ?? null) || !is_array($lease)
                        || !is_int($lease['generation'] ?? null) || !is_int($lease['global'] ?? null)) {
                        throw new \UnexpectedValueException('Unrecognized Relay key lease data.');
                    }
                    $valid = $lease['generation'] === $lease['global'];
                    if ($valid) {
                        $current++;
                    } else {
                        $stale++;
                    }
                    $bytes += $record['size'];
                    if (count($rows) < RelayCacheInspector::ROW_LIMIT) {
                        $name = (string) $key;
                        $rows[] = [
                            'endpoint' => $endpoint,
                            'key' => preg_match('//u', $name) === 1 ? $name : '0x' . bin2hex($name),
                            'type' => $record['type'], 'bytes' => $record['size'],
                            'lease' => $lease['id'] ?? null, 'generation' => $lease['generation'],
                            'global' => $lease['global'], 'status' => $valid ? 'Current' : 'Stale',
                        ];
                    }
                }
            }
        }
        return ['current' => $current, 'stale' => $stale, 'total_bytes' => $bytes, 'keys' => $rows];
    }
}
