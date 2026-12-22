<?php

namespace Mgrunder\RedisClientTester\Commands\Command;

use Mgrunder\RedisClientTester\Commands\Command;
use Mgrunder\RedisClientTester\Commands\FuzzInterface;
use Mgrunder\RedisClientTester\Commands\FuzzRawInterface;
use Mgrunder\RedisClientTester\Commands\FuzzConfig;

use Mgrunder\RedisClientTester\Commands\Traits\FuzzGeneric;
use Relay\Relay;
use Relay\Cluster;
use Redis;
use RedisCluster;

class bitcount extends Command implements FuzzInterface,
                                          FuzzRawInterface
{
    use FuzzGeneric;

    public function type(): string {
        return self::STRING;
    }

    public function flags(): int {
        return self::READ | self::CACHED;
    }

    private function fuzzGeneric(Redis|RedisCluster|Relay|Cluster $client,
                                 FuzzConfig $config, string $fn): mixed
    {
        $args = [$config->getRandomKey($this->type())];

        $optional = rand(0, 3);
        if ($optional >= 1)
            $args[] = rand(-1 * $config->getMaxLen(), $config->getMaxLen());
        if ($optional >= 2)
            $args[] = rand(-1 * $config->getMaxLen(), $config->getMaxLen());
        if ($optional >= 3) {
            $bybit = rand(0, 1) === 1;
            $args[] = $fn === 'execRaw' ? ($bybit ? 'BIT' : 'BYTE') : $bybit;
        }

        return $this->$fn($client, ...$args);
    }
}
