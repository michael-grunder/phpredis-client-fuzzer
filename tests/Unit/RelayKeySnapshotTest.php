<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Tests\Unit;

use Mgrunder\RedisClientTester\Sapi\RelayKeySnapshot;
use PHPUnit\Framework\TestCase;

final class RelayKeySnapshotTest extends TestCase
{
    public function testCurrentAndLegacyEntriesAcrossNodesIncludeStaleAndBinaryKeys(): void
    {
        $current = ['size' => 10, 'type' => 'string',
            'lease' => ['id' => 8, 'generation' => 2, 'global' => 2]];
        $stale = ['size' => 5, 'type' => 'hash',
            'lease' => ['id' => 8, 'generation' => 1, 'global' => 2]];
        $data = RelayKeySnapshot::summarize([
            'a' => ["\xff" => $current], 'b' => [17 => [$stale, $current]],
        ]);
        self::assertSame(2, $data['current']);
        self::assertSame(1, $data['stale']);
        self::assertSame(25, $data['total_bytes']);
        self::assertIsArray($data['keys']);
        self::assertSame(['0xff', '17', '17'], array_column($data['keys'], 'key'));
        self::assertSame(['a', 'b', 'b'], array_column($data['keys'], 'endpoint'));
        self::assertSame(['Current', 'Stale', 'Current'], array_column($data['keys'], 'status'));
    }
}
