<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester;

use Mgrunder\RedisClientTester\Commands\Command;
use Mgrunder\RedisClientTester\Commands\Registry;

final class CommandFilter
{
    public function apply(
        Registry $registry,
        RunConfiguration $configuration,
        bool $lintPatterns = false,
    ): Registry {
        // Check spellings against the full catalog, even in later AND groups.
        $names = $lintPatterns ? $registry->names() : null;
        $this->applyPatterns($registry, $configuration->commands, $names);
        foreach ($configuration->commandGroups as $group) {
            $this->applyPatterns($registry, $group, $names);
        }

        $excludedFlags = Command::RAW;
        if ($configuration->raw || $configuration->rawChaos) {
            $excludedFlags &= ~Command::RAW;
        }
        if (!$configuration->includeBlocking) {
            $excludedFlags |= Command::BLOCKING;
        }
        if (!$configuration->includeLocal) {
            $excludedFlags |= Command::LOCAL;
        }
        if (!$configuration->includeConnection) {
            $excludedFlags |= Command::CONNECTION;
        }
        if (!$configuration->includeAdmin) {
            $excludedFlags |= Command::ADMIN;
        }
        if (!$configuration->includeFlush) {
            $excludedFlags |= Command::FLUSH;
        }
        if (!$configuration->includeCrashing) {
            $excludedFlags |= Command::CRASH;
        }
        if (!$configuration->includeStateful) {
            $excludedFlags |= Command::STATEFUL;
        }

        $registry->filter(
            static fn (Command $command): bool => ($command->flags() & $excludedFlags) === 0,
        );

        foreach ($configuration->weights as $target => $weight) {
            $this->applyWeight($registry, $target, $weight);
        }

        if (count($registry) === 0) {
            throw new \UnderflowException('No commands remain after filtering');
        }

        $positiveWeight = false;
        foreach ($registry as $command) {
            $positiveWeight = $positiveWeight || $command->weight() > 0.0;
        }
        if (!$positiveWeight) {
            throw new \UnderflowException('At least one selected command must have a positive weight');
        }

        return $registry;
    }

    /**
     * @param list<string> $patterns
     * @param string[]|null $names
     */
    private function applyPatterns(Registry $registry, array $patterns, ?array $names): void
    {
        $includes = [];
        $excludes = [];

        foreach ($patterns as $input) {
            $input = strtolower(trim($input));
            if ($input === '') {
                continue;
            }

            $exclude = str_starts_with($input, '-');
            $pattern = ltrim($input, '+-');
            if ($pattern === '') {
                throw new \InvalidArgumentException("Invalid empty command pattern: {$input}");
            }
            // Validate even if earlier patterns matched or groups emptied the registry.
            if (str_starts_with($pattern, '@')) {
                if (Command::stringToFlag(substr($pattern, 1)) === 0) {
                    throw new \InvalidArgumentException("Unknown command flag: {$pattern}. "
                        . 'Available categories: @' . implode(', @', Command::flagNames(-1)));
                }
            } elseif ($names !== null && !array_any(
                $names, static fn (string $name): bool => fnmatch($pattern, $name),
            )) {
                throw new \InvalidArgumentException("No catalog command matches {$input}");
            }

            if ($exclude) {
                $excludes[] = $pattern;
            } else {
                $includes[] = $pattern;
            }
        }

        if ($includes !== []) {
            $registry->filter(fn (Command $command): bool => $this->matchesAny($command, $includes));
        }
        if ($excludes !== []) {
            $registry->filter(fn (Command $command): bool => !$this->matchesAny($command, $excludes));
        }
    }

    /** @param list<string> $patterns */
    private function matchesAny(Command $command, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (str_starts_with($pattern, '@')) {
                $flag = Command::stringToFlag(substr($pattern, 1));
                if (($command->flags() & $flag) !== 0) {
                    return true;
                }
            } elseif (fnmatch($pattern, $command->name())) {
                return true;
            }
        }

        return false;
    }

    private function applyWeight(Registry $registry, string $target, float $weight): void
    {
        $target = strtolower($target);
        if (!str_starts_with($target, '@')) {
            if (!$registry->setWeight($target, $weight)) {
                throw new \InvalidArgumentException("Unknown command in weight: {$target}");
            }
            return;
        }

        $flag = Command::stringToFlag(substr($target, 1));
        if ($flag === 0) {
            throw new \InvalidArgumentException("Unknown command flag in weight: {$target}");
        }

        $registry->apply(static function (Command $command) use ($flag, $weight): void {
            if (($command->flags() & $flag) !== 0) {
                $command->setWeight($weight);
            }
        });
    }
}
