<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Cli;

use Mgrunder\RedisClientTester\ClientConfiguration;
use Mgrunder\RedisClientTester\ClientFactory;
use Mgrunder\RedisClientTester\Stateful\CallableScenarioPeers;
use Mgrunder\RedisClientTester\Stateful\ScenarioPeers;
use Mgrunder\RedisClientTester\ClientType;
use Mgrunder\RedisClientTester\Tester;
use Mgrunder\RedisClientTester\Hooks\HookLoader;
use Mgrunder\RedisClientTester\Hooks\HookRegistry;
use Mgrunder\RedisClientTester\InvocationMode;
use Mgrunder\RedisClientTester\KeyReadGroup;
use Mgrunder\RedisClientTester\Log\Log;
use Mgrunder\RedisClientTester\OptionChoices;
use Mgrunder\RedisClientTester\RelayClusterOptions;
use Mgrunder\RedisClientTester\RunConfiguration;
use Mgrunder\RedisClientTester\SaturationMode;
use Mgrunder\RedisClientTester\SaturationTarget;

final class Application
{
    /** @var resource */
    private $output;

    /** @var resource */
    private $error;

    /**
     * @param resource|null $output Defaults to STDOUT.
     * @param resource|null $error Defaults to STDERR.
     */
    public function __construct(
        $output = null,
        $error = null,
        private readonly InvocationMode $defaultInvocationMode = InvocationMode::Strict,
    )
    {
        $this->output = $output ?? STDOUT;
        $this->error = $error ?? STDERR;
    }

    private const VALUE_OPTIONS = [
        'tls-options',
        'client', 'host', 'port', 'seeds', 'username', 'password', 'timeout',
        'read-timeout', 'serializer', 'compression', 'prefix', 'steps',
        'seconds', 'seed', 'forks', 'commands', 'weight', 'keys', 'members', 'shards',
        'key-skew', 'key-read-group',
        'min-length', 'max-length', 'max-value-bytes', 'max-command-keys', 'max-prefix-length',
        'wrongtype-chance', 'crossslot-chance', 'saturate-chance',
        'saturate-steps', 'saturate-target', 'saturate-mode', 'script-log', 'catch',
        'invocation-mode', 'include',
        'differential-tolerance-ms', 'differential-poll-ms',
        'scenarios', 'hook', 'hook-arg', 'deserialization-failure-chance',
        'output',
        'relay-failover', 'relay-distribute', 'relay-node-read-timeout',
        'relay-multikey-reordering', 'slave-failover',
    ];

    private const FLAG_OPTIONS = [
        'tls', 'persistent',
        'help', 'verbose', 'raw', 'raw-chaos', 'include-blocking', 'pick-client',
        'no-relay-compatibility', 'differential', 'allow-deserialization-mutations',
    ];

    private const REPEATABLE_OPTIONS = ['commands', 'weight', 'hook', 'hook-arg', 'key-read-group'];

    private const RELAY_CLUSTER_OPTIONS = [
        'relay-failover',
        'relay-distribute',
        'relay-node-read-timeout',
        'relay-multikey-reordering',
    ];

    /**
     * @internal Shared with the SAPI runner; does not create clients.
     * @param list<string> $arguments
     */
    public static function parseOptions(array $arguments): Options
    {
        return Options::parse($arguments, self::VALUE_OPTIONS, self::FLAG_OPTIONS, self::REPEATABLE_OPTIONS);
    }

    /**
     * @internal
     * @param array<string, mixed> $values
     * @return list<string>
     */
    public static function configurationArguments(array $values): array
    {
        return YamlConfiguration::options(
            $values, self::VALUE_OPTIONS, self::FLAG_OPTIONS, self::REPEATABLE_OPTIONS,
        );
    }

    /** @param list<string> $arguments */
    public function run(array $arguments): int
    {
        // Everything up to the point this flips is command-line handling: a
        // throwable before it means the run never had a chance to start, and
        // is reported with ExitCode::STARTUP so a supervisor can tell "this
        // invocation is broken" from "this run found something".
        $configured = false;

        try {
            $arguments = YamlConfiguration::expand($arguments,
                $this->defaultInvocationMode === InvocationMode::Coercive
                    ? 'coercive' : 'tester');
            $options = self::parseOptions($arguments);

            if ($options->has('help')) {
                $this->write($this->help());
                return 0;
            }

            $outputMode = OutputMode::parse($options->string('output', 'json'));
            $invocationMode = InvocationMode::parse(
                $options->string('invocation-mode', $this->defaultInvocationMode->value),
            );
            $saturationMode = SaturationMode::parse(
                $options->string('saturate-mode', SaturationMode::Natural->value),
            );
            $saturationTargetValue = $options->nullableString('saturate-target');
            $saturationTarget = $saturationTargetValue === null
                ? null
                : SaturationTarget::parse($saturationTargetValue);
            if ($saturationMode === SaturationMode::Fast
                && ($saturationTarget === null
                    || $options->optionalInteger('saturate-steps') === null)) {
                throw new \InvalidArgumentException(
                    '--saturate-mode=fast requires --saturate-target and --saturate-steps',
                );
            }
            $selection = self::commandSelection($options);

            if ($options->has('verbose')) {
                Log::setLogger(function (string $level, string $message, array $context): void {
                    $suffix = $context === [] ? '' : ' ' . json_encode($context, JSON_THROW_ON_ERROR);
                    $this->write("[{$level}] {$message}{$suffix}\n", true);
                });
            }

            $clientTypes = ClientTypeParser::parse($options->string('client', 'redis'));
            $host = $options->string('host', '127.0.0.1');
            $port = $options->integer('port', 6379);
            $seeds = Options::split($options->string('seeds', "{$host}:{$port}"));
            if ($seeds === []) {
                throw new \InvalidArgumentException('--seeds cannot be empty');
            }

            $username = $options->nullableString('username');
            $password = $options->nullableString('password');
            $auth = $username !== null && $password !== null
                ? [$username, $password]
                : $password;

            // Resolve the seed before anything random so that "pick a setting
            // for me" options are reproducible along with the command stream.
            // Tester::run() re-seeds with the same value, so a run that chooses
            // its settings randomly executes the same commands as one given
            // those settings by name.
            $seed = $options->optionalInteger('seed') ?? random_int(0, PHP_INT_MAX);
            mt_srand($seed);

            $forks = $options->integer('forks', 0);
            if ($forks < 0 || $forks > ForkPool::MAX_FORKS) {
                throw new \InvalidArgumentException(
                    '--forks must be between 0 and ' . ForkPool::MAX_FORKS,
                );
            }
            if ($forks > 0 && !ForkPool::supported()) {
                throw new \RuntimeException('--forks requires the pcntl extension');
            }

            $hooks = HookLoader::load(
                $options->repeated('hook'),
                HookLoader::parseArguments($options->repeated('hook-arg', splitCommas: false)),
            );
            // Seeded now, before ClientFactory announces clients, so a
            // postConstructor hook draws the same values a rerun with
            // --seed will draw. Tester::run() seeds it again with the same
            // value for the run itself.
            $hooks->setSeed($seed);

            $hasRelayClient = in_array(ClientType::Relay, $clientTypes, true)
                || in_array(ClientType::RelayCluster, $clientTypes, true);
            $hasRelayCluster = in_array(ClientType::RelayCluster, $clientTypes, true);

            if ($saturationTarget?->isPercentage() && !$hasRelayClient) {
                throw new \InvalidArgumentException(
                    'A percentage --saturate-target requires a Relay client',
                );
            }

            if (!$hasRelayCluster) {
                foreach (self::RELAY_CLUSTER_OPTIONS as $name) {
                    if ($options->has($name)) {
                        $this->write(
                            "Warning: --{$name} only applies to --client=relay-cluster, ignoring\n",
                            true,
                        );
                    }
                }
                $relayCluster = new RelayClusterOptions();
            } else {
                $relayCluster = new RelayClusterOptions(
                    failover: $this->choice($options, 'relay-failover', OptionChoices::relayFailover(), 'failover'),
                    distribute: $this->choice($options, 'relay-distribute', OptionChoices::relayDistribute(), 'distribute'),
                    nodeReadTimeout: $options->optionalNumber('relay-node-read-timeout'),
                    multikeyReordering: $this->choice(
                        $options,
                        'relay-multikey-reordering',
                        OptionChoices::relayMultikeyReordering(),
                        'multikey reordering',
                    ),
                );
            }

            $hasCluster = $hasRelayCluster || in_array(ClientType::RedisCluster, $clientTypes, true);
            $slaveFailover = null;
            if ($hasCluster) {
                $slaveFailover = $this->choice($options, 'slave-failover', OptionChoices::SLAVE_FAILOVER, 'slave failover');
            } elseif ($options->has('slave-failover')) {
                $this->write(
                    "Warning: --slave-failover only applies to cluster clients, ignoring\n",
                    true,
                );
            }

            $serializer = OptionChoices::resolve(
                $options->string('serializer', 'none'),
                OptionChoices::SERIALIZER,
                'serializer',
                $clientTypes,
            );
            $compression = OptionChoices::resolve(
                $options->string('compression', 'none'),
                OptionChoices::COMPRESSION,
                'compression',
                $clientTypes,
            );

            $tls = $options->tls();
            $clientConfigurations = [];
            foreach ($clientTypes as $type) {
                $clientConfigurations[] = new ClientConfiguration(
                    type: $type,
                    tls: $tls,
                    persistent: $options->has('persistent'),
                    host: $host,
                    port: $port,
                    seeds: $seeds,
                    timeout: $options->number('timeout', 1.0),
                    readTimeout: $options->number('read-timeout', 1.0),
                    auth: $auth,
                    prefix: $options->string('prefix', ''),
                    serializer: $serializer,
                    compression: $compression,
                    relayCompatibility: !$options->has('no-relay-compatibility'),
                    relayCluster: $type === ClientType::RelayCluster
                        ? $relayCluster
                        : new RelayClusterOptions(),
                    slaveFailover: $type->isCluster() ? $slaveFailover : null,
                );
            }

            // Built through a factory because a forked run gives every child
            // its own seed and its own reproduction script; everything else is
            // shared, and validation still happens here, before the fork.
            $scriptLog = $options->nullableString('script-log');
            $configure = fn (int $runSeed, ?string $runScriptLog): RunConfiguration => new RunConfiguration(
                ...$selection,
                maxSteps: $options->integer('steps', 100),
                maxSeconds: $options->number('seconds', 0.0),
                seed: $runSeed,
                keys: $options->integer('keys', 100),
                shards: $options->integer('shards', 16),
                members: $options->integer('members', 10),
                minLength: $options->integer('min-length', 4),
                maxLength: $options->integer('max-length', 32),
                maxValueBytes: $options->integer('max-value-bytes', 4097),
                allowDeserializationMutations: $options->has('allow-deserialization-mutations'),
                maxKeysPerCommand: $options->integer('max-command-keys', 10),
                maxPrefixLength: $options->integer('max-prefix-length', 0),
                wrongTypeChance: $options->number('wrongtype-chance', 0.0),
                crossSlotChance: $options->number('crossslot-chance', 0.0),
                saturateChance: $options->number('saturate-chance', 0.0),
                saturateSteps: $options->optionalInteger('saturate-steps'),
                saturateTarget: $saturationTarget?->resolve(),
                saturateMode: $saturationMode,
                scriptLog: $runScriptLog,
                catchPattern: $options->nullableString('catch'),
                differential: $options->has('differential'),
                differentialToleranceMs: $options->number('differential-tolerance-ms', 10.0),
                differentialPollIntervalMs: $options->number('differential-poll-ms', 1.0),
                scenarios: $options->csv('scenarios'),
                deserializationFailureChance: $options->number('deserialization-failure-chance', 0.0),
                invocationMode: $invocationMode,
                keySkew: $options->number('key-skew', 0.0),
                keyReadGroups: array_map(KeyReadGroup::parse(...), $options->repeated('key-read-group')),
            );

            $runConfiguration = $configure($seed, $scriptLog);

            // Every child of a forked run gets its own seed, drawn from the
            // reported one, so the processes fuzz different command streams
            // while the whole run stays reproducible from --seed and --forks.
            $childSeeds = [];
            for ($index = 0; $index < $forks; $index++) {
                $childSeeds[] = mt_rand(0, mt_getrandmax());
            }

            // The command line has been fully parsed and validated; from here
            // on a failure is a property of the target or the workload.
            $configured = true;

            if ($options->has('pick-client')) {
                $clientConfigurations = (new ClientTopologySelector())->select($clientConfigurations);
            }

            $factory = new ClientFactory($hooks);
            $clients = [];
            foreach ($clientConfigurations as $clientConfiguration) {
                $clients[] = $factory->create($clientConfiguration);
            }

            if ($forks === 0) {
                return $this->execute(
                    $clients,
                    $runConfiguration,
                    $hooks,
                    $outputMode,
                    $this->output,
                    $this->scenarioPeers($clients, $clientConfigurations, $factory, $runConfiguration),
                );
            }

            return (new ForkPool($this->output, $this->error))->run(
                $forks,
                /** @param resource $output */
                function (int $index, $output) use (
                    $clients,
                    $clientConfigurations,
                    $factory,
                    $childSeeds,
                    $configure,
                    $scriptLog,
                    $hooks,
                    $outputMode,
                ): int {
                    // The child's hook randomness derives from its own seed,
                    // as its workload does, so the clients re-created below
                    // are announced with the values a --seed rerun draws.
                    $hooks->setSeed($childSeeds[$index]);

                    // Redis and RedisCluster cannot be used after a fork: the
                    // child inherits the parent's socket. Relay and
                    // Relay\Cluster carry their own fork machinery, and
                    // exercising it is the point of --forks, so those clients
                    // are used exactly as inherited.
                    foreach ($clients as $position => $client) {
                        if ($client instanceof \Redis || $client instanceof \RedisCluster) {
                            $clients[$position] = $factory->create($clientConfigurations[$position]);
                        }
                    }

                    $childConfiguration = $configure(
                        $childSeeds[$index],
                        $this->childScriptLog($scriptLog, $index),
                    );

                    return $this->execute(
                        $clients,
                        $childConfiguration,
                        $hooks,
                        $outputMode,
                        $output,
                        // Built from the child's own clients, which were
                        // re-created above for Redis and RedisCluster.
                        $this->scenarioPeers(
                            $clients,
                            $clientConfigurations,
                            $factory,
                            $childConfiguration,
                        ),
                    );
                },
            );
        } catch (\Throwable $throwable) {
            $this->write('tester: ' . $throwable->getMessage() . "\n", true);
            return $configured ? ExitCode::FAILURE : ExitCode::STARTUP;
        }
    }

    /**
     * Runs one workload and writes its formatted result.
     *
     * @param list<\Redis|\RedisCluster|\Relay\Relay|\Relay\Cluster> $clients
     * @param resource $output Where the result is written; a forked child
     *        writes to its own socket instead of the shared output stream.
     */
    private function execute(
        array $clients,
        RunConfiguration $configuration,
        HookRegistry $hooks,
        OutputMode $outputMode,
        $output,
        ?ScenarioPeers $peers = null,
    ): int {
        $result = (new Tester($hooks, $peers))->run($clients, $configuration);

        fwrite($output, (new ResultFormatter())->format($result, $outputMode));

        return $result->caughtDiagnostic === null
            && !$result->hasDifferentialDivergence()
            && !$result->hasStatefulFailure()
            ? ExitCode::SUCCESS
            : ExitCode::FAILURE;
    }

    /**
     * Second connections for the scenarios that have to observe a client from
     * another connection. Each peer is built lazily from the same
     * `--client` configuration as the client it belongs to, so it shares its
     * prefix, database, serializer and target.
     *
     * @param list<\Redis|\RedisCluster|\Relay\Relay|\Relay\Cluster> $clients
     * @param list<ClientConfiguration> $clientConfigurations
     */
    private function scenarioPeers(
        array $clients,
        array $clientConfigurations,
        ClientFactory $factory,
        RunConfiguration $configuration,
    ): ?ScenarioPeers {
        if ($configuration->scenarios === []) {
            return null;
        }

        /** @var array<int, int> $positions */
        $positions = [];
        foreach ($clients as $position => $client) {
            $positions[spl_object_id($client)] ??= $position;
        }

        return new CallableScenarioPeers(
            static function (
                \Redis|\RedisCluster|\Relay\Relay|\Relay\Cluster $client,
            ) use ($positions, $clientConfigurations, $factory): \Redis|\RedisCluster|\Relay\Relay|\Relay\Cluster|null {
                $position = $positions[spl_object_id($client)] ?? null;
                if ($position === null || !isset($clientConfigurations[$position])) {
                    return null;
                }

                return $factory->create($clientConfigurations[$position]);
            },
        );
    }

    /**
     * Gives each forked child its own reproduction script so concurrent
     * children never overwrite one another's evidence.
     */
    private function childScriptLog(?string $path, int $index): ?string
    {
        if ($path === null) {
            return null;
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        if ($extension === '') {
            return $path . '.' . ($index + 1);
        }

        return substr($path, 0, -(strlen($extension) + 1)) . '.' . ($index + 1) . '.' . $extension;
    }

    /**
     * Reads an optional value option that names one of a fixed set of
     * settings, expanding the random sentinel into a concrete name.
     *
     * @param array<string, string> $choices Setting name to constant.
     */
    private function choice(Options $options, string $name, array $choices, string $kind): ?string
    {
        $value = $options->nullableString($name);

        return $value === null ? null : OptionChoices::resolve($value, $choices, $kind);
    }

    /**
     * @internal
     * @return array{commands: list<string>, commandGroups: list<list<string>>,
     *     weights: array<string, float>, raw: bool, includeBlocking: bool,
     *     includeLocal: bool, includeConnection: bool, includeAdmin: bool,
     *     includeFlush: bool, includeCrashing: bool, includeStateful: bool,
     *     rawChaos: bool}
     */
    public static function commandSelection(Options $options): array
    {
        $includes = IncludeCategories::parse($options->nullableString('include'));
        $commandGroups = $options->csvGroups('commands');
        return [
            'commands' => $commandGroups[0] ?? [],
            'commandGroups' => array_slice($commandGroups, 1),
            'weights' => self::weights($options->repeated('weight')),
            'raw' => $options->has('raw'),
            'includeBlocking' => $options->has('include-blocking'),
            'includeLocal' => $includes->local,
            'includeConnection' => $includes->connection,
            'includeAdmin' => $includes->admin,
            'includeFlush' => $includes->flush,
            'includeCrashing' => $includes->crash,
            'includeStateful' => $includes->stateful,
            'rawChaos' => $options->has('raw-chaos'),
        ];
    }

    /**
     * @param list<string> $values
     * @return array<string, float>
     */
    private static function weights(array $values): array
    {
        $weights = [];
        foreach ($values as $value) {
            if (!preg_match('/^(@?[a-zA-Z_]+):([0-9]+(?:\.[0-9]+)?)$/', $value, $matches)) {
                throw new \InvalidArgumentException("Invalid weight: " . var_export($value, true));
            }
            $weights[strtolower($matches[1])] = (float) $matches[2];
        }
        return $weights;
    }

    private function write(string $message, bool $error = false): void
    {
        $stream = $error ? $this->error : $this->output;
        fwrite($stream, $message);
    }

    private function help(): string
    {
        return str_replace(
            '{invocation-default}',
            $this->defaultInvocationMode->value,
            self::HELP,
        );
    }

    private const HELP = <<<'HELP'
tester - fuzz PhpRedis-compatible clients against a disposable Redis target

Usage:
  tester [options]

Clients and connection:
  --client=TYPE[:COUNT],...  redis, redis-cluster, relay, relay-cluster (default: redis)
                             COUNT creates that many client instances (default: 1;
                             maximum total: 10000)
  --pick-client              For mixed standalone/cluster lists, probe host/port
                             and keep matching clients. Single-topology lists
                             are unchanged, including deliberate mismatches.
  --tls                     Use TLS (including cluster seeds)
  --tls-options=JSON        PHP SSL context options; implies --tls
  --host=HOST                Standalone host (default: 127.0.0.1)
  --port=PORT                Standalone port (default: 6379)
  --seeds=HOST:PORT,...      Cluster seeds (defaults to host and port)
  --username=USER            ACL username
  --password=PASS            Password
  --timeout=SECONDS          Connect timeout (default: 1)
  --read-timeout=SECONDS     Read timeout (default: 1)
  --serializer=NAME[,NAME]   none, php, igbinary, msgpack, json, or random
  --compression=NAME[,NAME]  none, lzf, zstd, lz4, or random
  --prefix=PREFIX            Client key prefix
  --no-relay-compatibility   Disable Relay PhpRedis compatibility
  --persistent              Keep client connections across requests (default: off)

Cluster options (redis-cluster and relay-cluster):
  --slave-failover=MODE[,MODE]
                             OPT_SLAVE_FAILOVER: none, error, distribute,
                             distribute_slaves, or random (any is a synonym).
                             Unset by default. Applied before Relay's modern
                             failover and distribute options when combined.

Relay cluster options (relay-cluster only; each is verified via setOption()):
  --relay-failover=MODE[,MODE]
                             Cluster::OPT_FAILOVER retry strategy:
                             none, primary, random_replica, replicas, all,
                             or random
  --relay-distribute=MODE[,MODE]
                             Cluster::OPT_DISTRIBUTE readonly distribution:
                             none, random, random_replica, replicas, all;
                             use any to choose a mode at random, since random
                             is itself a distribution mode
  --relay-node-read-timeout=SECONDS
                             Cluster::OPT_NODE_READ_TIMEOUT per-node read
                             timeout override; 0 disables the override
  --relay-multikey-reordering=MODE[,MODE]
                             Cluster::OPT_MULTIKEY_REORDERING slot grouping:
                             none, reads, writes, all, or random

Run configuration:
  --steps=N                  Maximum executed operations (default: 100)
  --seconds=N                Maximum duration; 0 disables (default: 0)
  --seed=N                   Reproducible random seed (generated when omitted)
  --forks=N                  Run the workload in N pcntl_fork()ed children
                             instead of this process; 0 does not fork
                             (default: 0). Each child runs the full --steps or
                             --seconds workload with its own seed derived from
                             --seed, re-creating Redis and RedisCluster clients
                             because those cannot be used after a fork, and
                             using inherited Relay clients as-is. The parent
                             only supervises: it prints each child's result
                             whole as that child finishes, waits for all of
                             them, and exits with the most severe child status.
                             --script-log gets a per-child suffix.
  --commands=PATTERN,...     Include/exclude names, globs, or @flags
                            CSV positives use OR; repeat --commands for AND
                            E.g. --commands=@common --commands=@invalidating,@cached
  --weight=TARGET:N          Set command or @flag weight; repeatable
  --keys=N                   Generated key space (default: 100)
  --key-skew=N               Zipf popularity exponent, finite >= 0 (default: 0, uniform)
  --key-read-group=W:A       Relative share W of keys with read affinity A;
                             repeatable, W > 0 and 0 < A < 1. Defaults to no
                             read/write bias; preserves command weights.
  --members=N                Maximum generated members (default: 10)
  --shards=N                 Generated cluster hash tags (default: 16)
  --min-length=N             Minimum generated string length (default: 4)
  --max-length=N             Maximum generated string length (default: 32)
  --max-command-keys=N       Maximum keys in one command (default: 10)
  --max-prefix-length=N      Maximum random prefix length (default: 0)
  --wrongtype-chance=N       Probability from 0 to 1 of using a wrong key type (default: 0)
  --crossslot-chance=N       Probability from 0 to 1 that a single-slot command
                             gets keys in different cluster slots, forcing a
                             CROSSSLOT error (cluster only, default: 0)
  --saturate-chance=N        Probability from 0 to 1 of running a Relay cache
                             saturation event after a fuzz step (default: 0)
  --saturate-steps=N         Maximum whole-key reads per saturation event;
                             omitted means one pass over the known key space.
                             With --saturate-mode=fast it is required and splits
                             the target into that many bitmaps
  --saturate-target=TARGET   Read until Relay memory.used reaches a byte SIZE
                             (K/M/G/T suffixes use powers of 1024) or a percent
                             of Relay memory.total, such as 95.2%; overrides
                             steps and stops after one known-key-space pass
  --saturate-mode=MODE       natural reads existing keys; seeded writes generated
                             values before reading each key; fast grows one
                             SETBIT bitmap per step and reads it back, filling
                             the target quickly; churn seeds each key, then
                             wraps an optional whole read in partial cached
                             probes (lengths, members, ranges) so entries are
                             created, upgraded, and hit (default: natural).
                             fast requires --saturate-target and --saturate-steps
  --invocation-mode=MODE     Client call typing: strict or coercive
                             (default: {invocation-default})
  --script-log=FILE          Write an executable PHP reproduction script
  --hook=FILE                Load trusted PHP invocation and lifecycle hooks;
                             repeatable
  --hook-arg=HOOK.KEY=VALUE   Pass a string option to the named hook; repeatable.
                             HOOK is the hook filename without .php.
  --catch=STRING             Stop after a Redis error, warning, or exception
                             contains STRING (case-insensitive; exits nonzero)
  --differential             Compare cacheable reads using an ordered pair:
                             --client=redis,relay or redis-cluster,relay-cluster
  --differential-tolerance-ms=N
                             Wait up to N ms for a transient mismatch to converge
                             before reporting a divergence (default: 10)
  --differential-poll-ms=N   Delay between convergence attempts (default: 1)
  --output=MODE              json, simple, or detailed (default: json)
  --raw                      Enable raw-protocol command paths
  --max-value-bytes=N         Boundary-value string cap, 1..1048576 (default: 4097)
  --deserialization-failure-chance=N
                             Chance per step of a seeded cached callback failure;
                             0..1, default 0; requires --include=crash and PHP/igbinary.
                             Recursion is excluded. Use a supervised disposable worker.
  --allow-deserialization-mutations
                             Opt in to callbacks that close/reconfigure/re-enter clients
  --raw-chaos                Enable rawCommand calls with arbitrary scalar arguments
  --include-blocking         Enable blocking commands
  --include=CATEGORY,...     Enable opt-in command categories: admin, local,
                             connection, flush, stateful, crash, or all.
                             all enables every listed category except crash,
                             which must be named explicitly.
  --scenarios=NAME,...       Run seeded state-machine scenarios first:
                             transaction-exec, transaction-discard,
                             watch-unwatch-discard, transaction-mixed-replies,
                             transaction-cross-slot-replies,
                             transaction-error-alignment,
                             transaction-queue-error,
                             transaction-local-rejection, watch-abort,
                             watch-unwatch-commit, pipeline-replies,
                             queued-value-mutation, disconnect-recovery,
                             cache-hll, cache-collections,
                             cluster-queue-error, cluster-watch-abort,
                             cluster-error-alignment, lua-replies,
                             none, or random (random may select any safe subset).
                             Explicit --include=crash scenarios (never implicit):
                             deserialization-random, deserialization-exception,
                             deserialization-error, deserialization-type-error,
                             deserialization-value-error, deserialization-parse-error,
                             deserialization-fatal, deserialization-compile-fatal,
                             deserialization-user-fatal, deserialization-timeout,
                             deserialization-oom, deserialization-exit,
                             deserialization-recursion (requires an external timeout).
                             watch-abort, watch-unwatch-commit and
                             cluster-watch-abort open a second
                             connection from the same --client configuration
  --verbose                  Log command execution to stderr
  --config FILE              Load YAML workload options (CLI values take precedence)
  --help                     Show this help without connecting to Redis

Choosing a setting at random:
  Options with a fixed list of values also accept random (or any, which never
  collides with a value named random). One supported value is picked before
  the run using the same seed as the workload, so repeating the run with the
  reported --seed reproduces both the chosen settings and the commands. Values
  the loaded extension does not support are never picked. Pass a comma-separated
  subset, such as --serializer=none,php,igbinary,json, to choose randomly from
  only those values.

Hooks:
  Hook files are trusted PHP code and must return a callable accepting a
  HookRegistry, an InvocationHook object, or a lifecycle hook object.
  Factories also receive an array of --hook-arg strings as their second
  parameter; direct object files can read the local $arguments array.
  Example: --hook=hooks/evilresp.php --hook-arg=evilresp.mode=chaos
           --hook-arg=evilresp.chaos_min=5 --hook-arg=evilresp.chaos_max=75
  Add --hook-arg=evilresp.fresh_seed=1 for a new seed on each chaos arm attempt.
  Invocation hooks run after generated ScriptArg values are resolved and before
  reproduction logging or client dispatch, and may allow, reject, or replace
  the call. See hooks/no-msgpack.php.

  Lifecycle hooks only observe, and are registered with addLifecycleHook() or
  the onPostConstructor(), onPreCommand(), onPostCommand(), and
  onPreDestructor() registry methods:
    postConstructor  once per client object, before the fuzzer uses it
    preCommand       before each client call, with the final arguments
    postCommand      after each client call, with its reply or throwable
    preDestructor    when the fuzzer is done with a client, while it is still
                     connected and usable
  See hooks/lifecycle-example.php.

  A hook that needs random values draws them from
  HookRegistry::randomizer('name'), a generator derived from --seed and the
  name, so a rerun with the reported --seed makes the same choices without
  disturbing the command stream. See hooks/evilresp.php, which uses it to arm
  an evilresp proxy (EVILRESP_* environment variables select the candidates).

Exit status:
  0   the run finished and nothing was caught
  1   a caught diagnostic, a differential divergence, or a failed scenario
  78  startup failure: the command line was rejected or describes an unusable
      configuration, and no command was executed. harness stops a
      campaign when a run exits this way.

The target is mutated. Use only an explicitly selected disposable Redis instance.
HELP;
}
