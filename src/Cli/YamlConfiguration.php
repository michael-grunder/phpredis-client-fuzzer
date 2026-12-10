<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Cli;

use Mgrunder\RedisClientTester\CommandFilter;
use Mgrunder\RedisClientTester\Commands\Registry;
use Mgrunder\RedisClientTester\Differential\GeneratorOptions;
use Mgrunder\RedisClientTester\Harness\CommandTemplate;
use Mgrunder\RedisClientTester\Harness\HarnessOptions;
use Mgrunder\RedisClientTester\RunConfiguration;
use Symfony\Component\Yaml\Yaml;

/** Expand explicit CLI configuration before supervision or reproduction. */
final class YamlConfiguration
{
    private const RUNNERS = ['tester', 'coercive', 'sapi', 'compatibility', 'diff'];

    /**
     * @param list<string> $arguments
     * @return list<string>
     */
    public static function expand(array $arguments, string $runner): array
    {
        if ($runner === 'sapi' && in_array($arguments[0] ?? null, ['serve', 'client'], true)) {
            $mode = array_shift($arguments);
            return [$mode, ...self::expand($arguments, $mode)];
        }
        [$own, $child] = self::split($arguments);
        $file = null;
        $cli = [];
        for ($i = 0; $i < count($own); $i++) {
            $arg = $own[$i];
            if ($arg !== '--config' && !str_starts_with($arg, '--config=')) {
                $cli[] = $arg;
                continue;
            }
            if ($file !== null) {
                throw new \InvalidArgumentException('Use one --config file per invocation');
            }
            $file = $arg === '--config' ? ($own[++$i] ?? '') : substr($arg, 9);
            if ($file === '' || str_starts_with($file, '--')) {
                throw new \InvalidArgumentException('--config requires a file path');
            }
        }

        if ($file === null) {
            return self::expandChildren($arguments, $runner);
        }

        try {
            $data = self::read($file);
            $arguments = self::campaign($data, $runner, $cli, $child);
            $arguments = self::expandChildren($arguments, $runner);
            self::validate($arguments, $runner, isset($data['runner']));
            return $arguments;
        } catch (\Throwable $error) {
            throw new \InvalidArgumentException(
                "{$file}: {$error->getMessage()}", 0, $error,
            );
        }
    }

    /**
     * Resolve child files before validation, probes and reproduction.
     * @param list<string> $arguments
     * @return list<string>
     */
    private static function expandChildren(array $arguments, string $runner): array
    {
        [$own, $child] = self::split($arguments);
        if ($child !== null && $runner === 'harness' && $child !== []) {
            $index = preg_match('/^php\d*(?:\.\d+)?$/', basename($child[0])) === 1
                ? 1 : 0;
            $script = $child[$index] ?? '';
            $name = basename($script);
            $path = realpath($script);
            $bin = $GLOBALS['_composer_bin_dir'] ?? null;
            $bundled = $path !== false && (
                $path === dirname(__DIR__, 2) . '/bin/' . $name
                || is_string($bin) && $path === realpath($bin . '/' . $name)
            );
            if ($bundled && in_array($name, self::RUNNERS, true)) {
                $child = [...array_slice($child, 0, $index + 1),
                    ...self::expand(array_slice($child, $index + 1), $name)];
            }
        } elseif ($child !== null && in_array($runner, ['sapi', 'client'], true)) {
            $child = self::expand($child, 'tester');
        }

        return $child === null ? $own : [...$own, '--', ...$child];
    }

    /** @return array<string, mixed> */
    private static function read(string $file): array
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new \InvalidArgumentException('Cannot read configuration file');
        }
        $data = Yaml::parseFile($file, Yaml::PARSE_OBJECT_FOR_MAP
            | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE | Yaml::PARSE_DATETIME);
        if (!$data instanceof \stdClass) {
            throw new \InvalidArgumentException('Configuration must be a YAML mapping');
        }
        return self::mapping($data);
    }

    public static function lint(string $file, ?string $runner = null): void
    {
        $data = self::read($file);
        $runner ??= match (true) {
            array_key_exists('harness', $data) => 'harness',
            is_string($data['runner'] ?? null) => $data['runner'],
            array_key_exists('serve', $data) => 'serve',
            array_key_exists('client', $data) => 'client',
            array_key_exists('sapi', $data) => 'sapi',
            array_key_exists('compatibility', $data) => 'compatibility',
            default => 'tester',
        };
        $args = self::campaign($data, $runner, [], null);
        self::validate($args, $runner, isset($data['runner']));
    }

    /** @param list<string> $args */
    private static function validate(array $args, string $runner, bool $configuredRunner): void
    {
        if ($runner === 'harness') {
            // A harness-only preset receives its child command on the CLI.
            $options = HarnessOptions::parseExpanded(in_array('--', $args, true)
                ? $args : [...$args, '--help']);
            if ($options->command === []) {
                return;
            }
            (new CommandTemplate($options->command))->validate();
            if (!$configuredRunner) {
                return;
            }
            $runner = basename($options->command[0]);
            $args = array_slice($options->command, 1);
        }
        if ($runner === 'serve') {
            return;
        }
        if ($runner === 'diff') {
            $options = DiffApplication::parseOptions($args);
            new GeneratorOptions(commands: DiffApplication::selectedCommands($options));
            return;
        }
        if ($runner === 'compatibility') {
            [, $args] = CompatibilityApplication::split($args);
        } elseif ($runner === 'sapi' || $runner === 'client') {
            [, $workload] = self::split($args);
            $args = $workload ?? [];
        }
        $selection = Application::commandSelection(Application::parseOptions($args));
        (new CommandFilter())->apply(
            new Registry(), new RunConfiguration(...$selection), lintPatterns: true,
        );
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $cli
     * @param list<string>|null $child
     * @return list<string>
     */
    private static function campaign(
        array $data, string $runner, array $cli, ?array $child,
    ): array {
        if (array_key_exists('runner', $data) && !is_string($data['runner'])) {
            throw new \InvalidArgumentException('runner must be a string');
        }
        $selected = $data['runner'] ?? ($runner === 'harness' ? null : $runner);
        $runners = in_array($runner, ['serve', 'client'], true) ? [$runner] : self::RUNNERS;
        if ($selected !== null && !in_array($selected, $runners, true)) {
            throw new \InvalidArgumentException('Unknown runner; expected '
                . implode(', ', $runners));
        }
        if ($runner !== 'harness' && $selected !== $runner) {
            throw new \InvalidArgumentException("runner must be {$runner} for this binary");
        }
        $allowed = ['runner'];
        if ($runner === 'harness') {
            $allowed[] = 'harness';
        }
        if ($selected !== null) {
            if ($selected !== 'serve') {
                $allowed[] = 'workload';
            }
            if (in_array($selected, ['sapi', 'compatibility', 'serve', 'client'], true)) {
                $allowed[] = $selected;
            }
        }
        foreach ($data as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                throw new \InvalidArgumentException("Unexpected configuration key: {$key}");
            }
            if ($key !== 'runner' && !$value instanceof \stdClass) {
                throw new \InvalidArgumentException("{$key} must be a YAML mapping");
            }
        }

        if ($runner === 'harness') {
            $args = [...HarnessOptions::configurationArguments(self::section($data, 'harness')), ...$cli];
            if ($selected === null) {
                return $child === null ? $args : [...$args, '--', ...$child];
            }
            if (isset($child[0]) && !str_starts_with($child[0], '--')) {
                throw new \InvalidArgumentException(
                    'With a configured runner, put only its option overrides after --',
                );
            }
            return [...$args, '--', dirname(__DIR__, 2) . '/bin/' . $selected,
                ...self::runnerArguments($data, $selected, $child ?? [])];
        }

        return self::runnerArguments($data, $runner,
            $child === null ? $cli : [...$cli, '--', ...$child]);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $cli
     * @return list<string>
     */
    private static function runnerArguments(array $data, string $runner, array $cli): array
    {
        if ($runner === 'serve') {
            return [...SapiSoakApplication::configurationArguments('serve',
                self::section($data, 'serve')), ...$cli];
        }
        $workload = self::section($data, 'workload');
        $args = $runner === 'diff'
            ? DiffApplication::configurationArguments($workload)
            : Application::configurationArguments($workload);
        if ($runner === 'sapi' || $runner === 'client') {
            [$server, $child] = self::split($cli);
            $values = self::section($data, $runner);
            $controls = $runner === 'sapi'
                ? SapiApplication::configurationArguments($values)
                : SapiSoakApplication::configurationArguments('client', $values);
            return [...$controls, ...$server, '--', ...$args, ...($child ?? [])];
        }
        if ($runner === 'compatibility') {
            $args = [...CompatibilityApplication::configurationArguments(
                self::section($data, 'compatibility'),
            ), ...$args];
        }
        return [...$args, ...$cli];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function section(array $data, string $name): array
    {
        $value = $data[$name] ?? new \stdClass();
        if (!$value instanceof \stdClass) {
            throw new \InvalidArgumentException("{$name} must be a YAML mapping");
        }
        return self::mapping($value);
    }

    /** @return array<string, mixed> */
    private static function mapping(\stdClass $value): array
    {
        $result = [];
        foreach (get_object_vars($value) as $key => $entry) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException('Configuration keys must be strings');
            }
            $result[$key] = $entry;
        }
        return $result;
    }

    /**
     * @param list<string> $arguments
     * @return array{list<string>, list<string>|null}
     */
    private static function split(array $arguments): array
    {
        $separator = array_search('--', $arguments, true);
        return $separator === false ? [$arguments, null]
            : [array_slice($arguments, 0, $separator), array_slice($arguments, $separator + 1)];
    }

    /**
     * Use the owning parser's option catalog; never maintain a second schema.
     * @param array<string, mixed> $values
     * @param list<string> $valueOptions
     * @param list<string> $flagOptions
     * @param list<string> $repeatable
     * @return list<string>
     */
    public static function options(
        array $values, array $valueOptions, array $flagOptions, array $repeatable,
    ): array {
        $arguments = [];
        foreach ($values as $name => $value) {
            if (in_array($name, $flagOptions, true)) {
                if (!is_bool($value)) {
                    throw new \InvalidArgumentException("{$name} must be true or false");
                }
                if ($value) {
                    $arguments[] = '--' . $name;
                }
                continue;
            }
            if (!in_array($name, $valueOptions, true)) {
                throw new \InvalidArgumentException("Unknown option: {$name}");
            }
            if (is_array($value) && (!array_is_list($value)
                || !in_array($name, $repeatable, true))) {
                throw new \InvalidArgumentException("{$name} does not accept a list");
            }
            foreach (is_array($value) ? $value : [$value] as $entry) {
                if (!is_string($entry) && !is_int($entry) && !is_float($entry)
                    || is_float($entry) && !is_finite($entry)) {
                    throw new \InvalidArgumentException("{$name} requires a string or finite number");
                }
                $arguments[] = '--' . $name . '=' . $entry;
            }
        }
        return $arguments;
    }
}
