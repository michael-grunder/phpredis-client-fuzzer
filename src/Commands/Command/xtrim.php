<?php

namespace Mgrunder\RedisClientTester\Commands\Command;

use Mgrunder\RedisClientTester\Commands\Command;
use Mgrunder\RedisClientTester\Commands\ProxyInterface;
use Mgrunder\RedisClientTester\Commands\KeySample;
use Mgrunder\RedisClientTester\Commands\FuzzInterface;
use Mgrunder\RedisClientTester\Commands\FuzzRawInterface;
use Mgrunder\RedisClientTester\Commands\FuzzConfig;
use Mgrunder\RedisClientTester\Data\Events;

use Redis;
use RedisCluster;
use Relay\Relay;
use Relay\Cluster;

class xtrim extends Command implements FuzzInterface, FuzzRawInterface {
    public function type(): string {
        return self::STREAM;
    }

    public function flags(): int {
        return self::WRITE;
    }

    public function fuzz(Redis|RedisCluster|Relay|Cluster $client,
                         FuzzConfig $config): mixed
    {
        $minid = rand(0, 1) === 1;
        $approx = rand(0, 1) === 1;
        /* RedisCluster's stub declares an int, but it parses a string too. */
        $args = [
            $config->getRandomKey($this->type()),
            $minid
                ? Events::instance()->randomId()
                : (string) rand(0, $config->getMembers()),
        ];

        if ($minid || rand(0, 1) === 1) {
            $args[] = $approx;
            if ($minid || rand(0, 1) === 1) {
                $args[] = $minid;
                /* LIMIT is only valid together with approximate trimming. */
                if ($approx && rand(0, 1) === 1)
                    $args[] = rand(0, $config->randomMemberCount());
            }
        }

        return $this->exec($client, ...$args);
    }

    public function fuzzRaw(Redis|RedisCluster|Relay|Cluster $client,
                            FuzzConfig $config): mixed
    {
        $rand = rand();

        $args = [
            $config->getRandomKey($this->type()),
        ];

        $minid = ($rand & 1) !== 0;
        $approx = ($rand & 2) !== 0;
        array_push(
            $args,
            $minid ? 'MINID' : 'MAXLEN',
            $approx ? '~' : '=',
            $minid ? Events::instance()->randomId() : rand(0, $config->getMembers()),
        );

        /* LIMIT is only valid together with approximate trimming. */
        if ($approx && $rand & 4) {
            $args[] = 'LIMIT';
            $args[] = rand(0, $config->getMembers());
        }

        return $this->execRaw($client, ...$args);
    }
}
