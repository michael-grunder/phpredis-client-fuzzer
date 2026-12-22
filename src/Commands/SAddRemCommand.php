<?php

namespace Mgrunder\RedisClientTester\Commands;

use Relay\Relay;
use Relay\Cluster;
use Redis;
use RedisCluster;

abstract class SAddRemCommand extends KeyMemsCommand {
    public function flags(): int {
        return self::WRITE | self::INVALIDATING;
    }

    public function type(): string {
        return self::SET;
    }
}
