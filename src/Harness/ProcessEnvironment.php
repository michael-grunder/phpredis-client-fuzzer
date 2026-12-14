<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Harness;

final class ProcessEnvironment
{
    /**
     * @param list<string> $assignments
     * @return list<string> One NAME=VALUE per variable, later settings win.
     */
    public static function assignments(array $assignments, string $option = 'env'): array
    {
        $environment = [];
        foreach ($assignments as $assignment) {
            $equals = strpos($assignment, '=');
            if ($equals === false || $equals === 0 || str_contains($assignment, "\0")) {
                throw new \InvalidArgumentException("--{$option} requires NAME=VALUE with a nonempty name and no NUL bytes");
            }
            $environment[substr($assignment, 0, $equals)] = $assignment;
        }
        return array_values($environment);
    }

    /**
     * @param list<string> $assignments
     * @return list<string>
     */
    public static function prefix(array $assignments): array
    {
        return $assignments === [] ? [] : ['/usr/bin/env', '--', ...$assignments];
    }
}
