<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Tests\Unit;

use Mgrunder\RedisClientTester\Commands\Registry;
use Mgrunder\RedisClientTester\Commands\FuzzInterface;
use Mgrunder\RedisClientTester\Commands\FuzzRawInterface;
use Mgrunder\RedisClientTester\Commands\FuzzConfig;
use Mgrunder\RedisClientTester\ClientInvoker;
use Mgrunder\RedisClientTester\RunConfiguration;
use Mgrunder\RedisClientTester\Tester;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisCluster;
use Relay\Cluster;
use Relay\Relay;

trait RecordsUnknownCommand
{
    /** @var list<list<mixed>> */
    public array $calls = [];
    private ?string $lastError = null;

    public function __construct()
    {
    }

    /** @param mixed ...$args */
    public function rawCommand(mixed ...$args): mixed
    {
        if (in_array('command', $args, true)) {
            return [['get']];
        }
        $this->calls[] = array_values($args);
        $this->lastError = 'ERR unknown command';

        return false;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function clearLastError(): bool
    {
        $this->lastError = null;

        return true;
    }

    public function getOption(int $option): mixed
    {
        return 0;
    }
}

final class RecordingInvoker implements ClientInvoker
{
    /** @var list<array{string, list<mixed>}> */
    private array $calls = [];

    /** @return list<array{string, list<mixed>}> */
    public function takeCalls(): array
    {
        $calls = $this->calls;
        $this->calls = [];

        return $calls;
    }

    public function invoke(
        \Redis|\RedisCluster|\Relay\Relay|\Relay\Cluster $client,
        string $method,
        array $arguments,
    ): mixed {
        $this->calls[] = [$method, $arguments];

        return match ($method) {
            'getMode' => \Redis::ATOMIC,
            'getLastError' => null,
            default => false,
        };
    }
}

final class RawCommandTest extends TestCase
{
    /** Every raw generator must emit scalars through rawCommand(). */
    public function testRawSurfacesNeverFallBackToTheClientMethod(): void
    {
        $invoker = new RecordingInvoker();
        // A serializer makes the value generator produce arrays and objects.
        $client = new \Redis();
        $client->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);
        mt_srand(42);

        foreach (new Registry() as $name => $command) {
            if (!$command instanceof FuzzRawInterface) {
                continue;
            }
            $command->setClientInvoker($invoker);
            for ($i = 0; $i < 25; $i++) {
                $config = (new FuzzConfig())->setMembers(4);
                $config->beginCommand($command, true);
                $command->fuzzRaw($client, $config);

                $calls = $invoker->takeCalls();
                $methods = array_map(strtolower(...), array_column($calls, 0));
                self::assertContains('rawcommand', $methods, "{$name} never used rawCommand()");
                foreach ($calls as [$method, $arguments]) {
                    if ($name !== 'rawcommand') {
                        self::assertNotSame($name, strtolower($method), "{$name} raw call used the client method");
                    }
                    if (strtolower($method) === 'rawcommand') {
                        foreach ($arguments as $argument) {
                            // rawCommand() sends null as an empty string.
                            self::assertTrue($argument === null || is_scalar($argument), "{$name}: " . get_debug_type($argument));
                        }
                    }
                }
            }
        }
    }

    /** Strict clients reject integers where they declare booleans or strings. */
    public function testNormalSurfacesUseDeclaredArgumentTypes(): void
    {
        $types = [
            'bitcount' => ['string', 'int', 'int', 'bool'],
            'bitpos' => ['string', 'bool', 'int', 'int', 'bool'],
            'setbit' => ['string', 'int', 'bool'],
            'xautoclaim' => ['string', 'string', 'string', 'int', 'string', 'int', 'bool'],
            'xtrim' => ['string', 'string', 'bool', 'bool', 'int'],
        ];
        $invoker = new RecordingInvoker();
        $client = new \Redis();
        $registry = new Registry();
        mt_srand(42);

        foreach ($types as $name => $expected) {
            $command = $registry->get($name);
            self::assertInstanceOf(FuzzInterface::class, $command);
            $command->setClientInvoker($invoker);
            for ($i = 0; $i < 50; $i++) {
                $config = (new FuzzConfig())->setMembers(4);
                $config->beginCommand($command);
                $command->fuzz($client, $config);
                $seen = 0;
                foreach ($invoker->takeCalls() as [$method, $arguments]) {
                    if (strtolower($method) !== $name) {
                        continue;
                    }
                    $seen++;
                    self::assertSame(
                        array_slice($expected, 0, count($arguments)),
                        array_map(get_debug_type(...), $arguments),
                        $name,
                    );
                }
                self::assertSame(1, $seen, $name);
            }
        }
    }

    /** @return iterable<string, array{class-string}> */
    public static function clients(): iterable
    {
        foreach ([Redis::class, RedisCluster::class, Relay::class, Cluster::class] as $class) {
            yield $class => [$class];
        }
    }

    /** @param class-string $class */
    #[DataProvider('clients')]
    public function testUnknownCommandRunsWithoutRawOptions(string $class): void
    {
        if (!class_exists($class)) {
            self::markTestSkipped($class . ' is not loaded');
        }

        $client = match ($class) {
            Redis::class => new class extends Redis {
                use RecordsUnknownCommand;
            },
            RedisCluster::class => new class extends RedisCluster {
                use RecordsUnknownCommand;
            },
            Relay::class => new class extends Relay {
                use RecordsUnknownCommand;
            },
            Cluster::class => new class extends Cluster {
                use RecordsUnknownCommand;
            },
            default => self::fail('Unknown client ' . $class),
        };
        $configuration = new RunConfiguration(
            commands: ['rawcommand'], maxSteps: 3, seed: 42,
        );
        $result = (new Tester())->run([$client], $configuration);

        self::assertSame(['rawcommand'], $result->selectedCommands);
        self::assertCount(3, $client->calls);
        foreach ($client->calls as $args) {
            if ($client instanceof RedisCluster || $client instanceof Cluster) {
                $route = array_shift($args);
                self::assertIsString($route);
                self::assertMatchesRegularExpression(
                    '/^redis-client-tester:\\{[0-9]+}:route$/', $route,
                );
            }
            self::assertSame(['REDIS-CLIENT-TESTER-NO-SUCH-COMMAND'], $args);
        }
        foreach ($result->outcomes as $outcome) {
            self::assertSame('normal', $outcome->operation);
            self::assertSame(['ERR unknown command'], $outcome->redisErrors);
            self::assertSame([], $outcome->warnings);
            self::assertNull($outcome->exception);
        }
        self::assertSame([], $result->problematicCommands);

        $calls = $client->calls;
        $client->calls = [];
        (new Tester())->run([$client], $configuration);
        self::assertSame($calls, $client->calls);
    }
}
