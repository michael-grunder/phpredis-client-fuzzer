<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Tests\Unit;

use Mgrunder\RedisClientTester\Cli\ExitCode;
use Mgrunder\RedisClientTester\Cli\ForkPool;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pcntl')]
final class ForkPoolTest extends TestCase
{
    #[RequiresPhpExtension('posix')]
    public function testDescriptorsBeyondTheSelectLimitAreCollected(): void
    {
        $limits = posix_getrlimit(POSIX_RLIMIT_NOFILE);
        self::assertIsArray($limits);
        [$soft, $hard] = array_values($limits);
        if (is_int($hard) && $hard < 1200) {
            self::markTestSkipped('The hard descriptor limit is too low');
        }
        if (is_int($soft) && $soft < 1200
            && !posix_setrlimit(POSIX_RLIMIT_NOFILE, 1200, is_int($hard) ? $hard : -1)) {
            self::markTestSkipped('The descriptor limit cannot be raised');
        }

        $held = [];
        try {
            for ($i = 0; $i < 1050; $i++) {
                $held[] = fopen('/dev/null', 'r');
            }
            $output = self::stream();
            $status = (new ForkPool($output, self::stream()))->run(
                1,
                static fn (int $index, $stream): int => fwrite($stream, 'done') === 4
                    ? ExitCode::SUCCESS : ExitCode::FAILURE,
            );
        } finally {
            foreach ($held as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            if (is_int($soft) && $soft < 1200) {
                posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, is_int($hard) ? $hard : -1);
            }
        }

        self::assertSame(ExitCode::SUCCESS, $status);
        self::assertSame('done', self::contents($output));
    }

    #[RequiresPhpExtension('posix')]
    public function testAStopSignalPreventsFurtherForks(): void
    {
        $error = self::stream();
        $parent = posix_getpid();

        $status = (new ForkPool(self::stream(), $error))->run(
            400,
            static function (int $index, $stream) use ($parent): int {
                if ($index === 0) {
                    posix_kill($parent, SIGTERM);
                }
                sleep(10);

                return ExitCode::SUCCESS;
            },
        );

        self::assertSame(ExitCode::FAILURE, $status);
        self::assertStringContainsString('interrupted before starting child', self::contents($error));
    }

    public function testEveryChildResultIsCollectedWhole(): void
    {
        $output = self::stream();
        $error = self::stream();

        // Larger than a pipe buffer, so a child writing straight to the shared
        // output stream would be free to interleave with its siblings.
        $size = 256 * 1024;

        $status = (new ForkPool($output, $error))->run(
            3,
            static function (int $index, $stream) use ($size): int {
                for ($written = 0; $written < $size; $written += 4096) {
                    fwrite($stream, str_repeat((string) $index, 4096));
                    usleep(100);
                }

                return ExitCode::SUCCESS;
            },
        );

        $contents = self::contents($output);

        self::assertSame(ExitCode::SUCCESS, $status);
        self::assertSame('', self::contents($error));
        self::assertSame($size * 3, strlen($contents));
        foreach (['0', '1', '2'] as $index) {
            self::assertStringContainsString(str_repeat($index, $size), $contents);
        }
    }

    public function testChildIndexesAreZeroBasedAndSequential(): void
    {
        $output = self::stream();
        $error = self::stream();

        $status = (new ForkPool($output, $error))->run(
            4,
            static function (int $index, $stream): int {
                fwrite($stream, "child {$index}\n");

                return ExitCode::SUCCESS;
            },
        );

        $lines = explode("\n", trim(self::contents($output)));
        sort($lines);

        self::assertSame(ExitCode::SUCCESS, $status);
        self::assertSame(['child 0', 'child 1', 'child 2', 'child 3'], $lines);
    }

    public function testTheMostSevereChildStatusIsReturned(): void
    {
        $output = self::stream();
        $error = self::stream();

        $status = (new ForkPool($output, $error))->run(
            3,
            static fn (int $index, $stream): int => match ($index) {
                0 => ExitCode::SUCCESS,
                1 => ExitCode::FAILURE,
                default => ExitCode::STARTUP,
            },
        );

        self::assertSame(ExitCode::STARTUP, $status);
        self::assertSame('', self::contents($error));
    }

    public function testAThrowingChildFailsTheRunAndIsReported(): void
    {
        $output = self::stream();
        // A child reports through the inherited descriptor, so this one has to
        // be a real file rather than per-process memory.
        $error = self::fileStream();

        $status = (new ForkPool($output, $error))->run(
            1,
            static function (int $index, $stream): int {
                throw new \RuntimeException('the child could not connect');
            },
        );

        self::assertSame(ExitCode::FAILURE, $status);
        self::assertStringContainsString(
            'child 1: the child could not connect',
            self::contents($error),
        );
    }

    #[RequiresPhpExtension('posix')]
    public function testASignalledChildFailsTheRunAndNamesTheSignal(): void
    {
        $output = self::stream();
        $error = self::stream();

        $status = (new ForkPool($output, $error))->run(
            1,
            static function (int $index, $stream): int {
                fwrite($stream, "started\n");
                fflush($stream);
                posix_kill(posix_getpid(), SIGKILL);

                return ExitCode::SUCCESS;
            },
        );

        self::assertSame(ExitCode::FAILURE, $status);
        self::assertSame("started\n", self::contents($output));
        self::assertStringContainsString(
            'terminated by signal ' . SIGKILL,
            self::contents($error),
        );
    }

    /** @return resource */
    private static function fileStream()
    {
        $stream = tmpfile();
        self::assertIsResource($stream);

        return $stream;
    }

    /** @return resource */
    private static function stream()
    {
        $stream = fopen('php://temp', 'w+');
        self::assertIsResource($stream);

        return $stream;
    }

    /** @param resource $stream */
    private static function contents($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
