<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Tests\Unit;

use Mgrunder\RedisClientTester\Hooks\HookAction;
use Mgrunder\RedisClientTester\Hooks\HookDecision;
use Mgrunder\RedisClientTester\Hooks\HookLoader;
use Mgrunder\RedisClientTester\Hooks\PendingInvocation;
use PHPUnit\Framework\TestCase;

/** Drives hooks/clamp-read-timeout.php's backoff clamp without a server. */
final class ClampReadTimeoutHookTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('FUZZ_MAX_BACKOFF_MS');
    }

    public function testHugeBackoffBaseAndCapAreClamped(): void
    {
        $client = new \Redis();

        foreach ([\Redis::OPT_BACKOFF_BASE, \Redis::OPT_BACKOFF_CAP] as $option) {
            // The values from the captured rr trace (~11.8 and ~4.4 days).
            foreach ([1021132941, 383889820, '1021132941'] as $value) {
                $decision = $this->decide($client, [$option, $value]);
                self::assertSame(HookAction::Replace, $decision->action);
                self::assertSame([$option, 500], $decision->arguments);
            }
        }
    }

    public function testValuesTheExtensionAcceptsSafelyOrRejectsPassThrough(): void
    {
        $client = new \Redis();

        foreach ([0, 200, 500, -1, null, 'abc', PHP_INT_MAX] as $value) {
            $decision = $this->decide($client, [\Redis::OPT_BACKOFF_BASE, $value]);
            self::assertSame(HookAction::Allow, $decision->action, var_export($value, true));
        }
        $decision = $this->decide($client, [\Redis::OPT_MAX_RETRIES, 1021132941]);
        self::assertSame(HookAction::Allow, $decision->action);
    }

    public function testTheBoundCanBeMovedFromTheEnvironment(): void
    {
        putenv('FUZZ_MAX_BACKOFF_MS=50');
        $decision = $this->decide(new \Redis(), [\Redis::OPT_BACKOFF_CAP, 51]);

        self::assertSame([\Redis::OPT_BACKOFF_CAP, 50], $decision->arguments);
    }

    public function testRelayClientsUseRelayConstants(): void
    {
        if (!class_exists(\Relay\Relay::class)) {
            self::markTestSkipped('Relay is not loaded');
        }
        $option = \Relay\Relay::OPT_BACKOFF_BASE;
        $decision = $this->decide(new \Relay\Relay(), [$option, 1021132941]);

        self::assertSame([$option, 500], $decision->arguments);
    }

    /** @param list<mixed> $arguments */
    private function decide(\Redis|\Relay\Relay $client, array $arguments): HookDecision
    {
        $hooks = HookLoader::load([dirname(__DIR__, 2) . '/hooks/clamp-read-timeout.php']);

        return $hooks->beforeInvocation(
            new PendingInvocation('setoption', $client, 'setOption', $arguments),
        );
    }
}
