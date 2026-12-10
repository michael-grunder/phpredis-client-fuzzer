<?php

declare(strict_types=1);

use Mgrunder\RedisClientTester\Hooks\ClientEvent;
use Mgrunder\RedisClientTester\Hooks\PreDestructorHook;
use Mgrunder\RedisClientTester\Sapi\RelayKeySnapshot;

return new class implements PreDestructorHook {
    public function preDestructor(ClientEvent $event): void
    {
        $directory = $_SERVER['DOCUMENT_ROOT'] ?? null;
        if (PHP_SAPI === 'cli-server' && is_string($directory)
            && ($event->client instanceof Relay\Relay || $event->client instanceof Relay\Cluster)) {
            RelayKeySnapshot::capture($directory, $event->client);
        }
    }
};
