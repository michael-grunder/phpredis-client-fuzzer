<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester;

use Mgrunder\RedisClientTester\Commands\Command;
use Mgrunder\RedisClientTester\Commands\FuzzConfig;
use Mgrunder\RedisClientTester\Commands\FuzzInterface;
use Mgrunder\RedisClientTester\Commands\FuzzRawInterface;
use Mgrunder\RedisClientTester\Commands\Registry;
use Mgrunder\RedisClientTester\Commands\SlotPolicy;
use Mgrunder\RedisClientTester\Coverage\ServerCommands;
use Mgrunder\RedisClientTester\Hooks\HookEvent;
use Mgrunder\RedisClientTester\Hooks\HookExecutionFailed;
use Mgrunder\RedisClientTester\Hooks\HookRegistry;
use Mgrunder\RedisClientTester\Hooks\InvocationRejected;
use Mgrunder\RedisClientTester\Log\Log;
use Mgrunder\RedisClientTester\Stateful\ScenarioPeers;
use Mgrunder\RedisClientTester\Stateful\StatefulScenarioRunner;
use Redis;
use RedisCluster;
use Relay\Cluster;
use Relay\Relay;

final class Tester
{
    private const RELAY_STATS_SAMPLE_INTERVAL = 100;
    private const MAX_CONSECUTIVE_HOOK_REJECTIONS = 10000;

    /**
     * @param ScenarioPeers|null $peers Optional source of a second connection
     *        for the stateful scenarios that need one to prove watch
     *        semantics. Without it those scenarios report `skipped`.
     */
    public function __construct(
        private readonly ?HookRegistry $hooks = null,
        private readonly ?ScenarioPeers $peers = null,
    ) {
    }

    /**
     * @param list<object> $clients
     */
    public function run(array $clients, RunConfiguration $configuration = new RunConfiguration()): TestResult
    {
        $clients = $this->normalizeClients($clients);
        /* The seed is fixed before any hook runs so that a postConstructor
           hook drawing from HookRegistry::randomizer() is reproducible from
           it, just like the command stream mt_srand() below derives from it. */
        $seed = $configuration->seed ?? random_int(0, PHP_INT_MAX);
        $this->hooks?->setSeed($seed);
        /* Hand every client to postConstructor hooks before anything inspects
           or uses it. Clients built by ClientFactory were already announced
           there; the registry only announces each object once. */
        $this->announceClients($clients);
        $clientInvoker = $configuration->invocationMode->invoker();
        $differentialOracle = $this->differentialOracle(
            $clients,
            $configuration,
            $clientInvoker,
        );
        $executionClients = $differentialOracle === null
            ? $clients
            : [$differentialOracle->subject()];
        $serverCommands = $this->serverCommands($clients);
        $relayStats = $this->relayStatsCollector($clients);

        mt_srand($seed);
        $this->hooks?->resetRejections();

        $registry = (new CommandFilter())->apply(new Registry(), $configuration);
        $registry->apply(
            function (Command $command) use ($clientInvoker, $configuration): void {
                $command->setClientInvoker($clientInvoker);
                $command->setAllowDeserializationMutations($configuration->allowDeserializationMutations);
                $command->setInvocationHook($this->hooks);
            },
        );
        $registry->filter(
            fn (Command $command): bool => $this->eligibleClients(
                $executionClients,
                $command,
                $configuration->raw,
                $configuration->rawChaos,
            ) !== [],
        );
        if (count($registry) === 0) {
            throw new \UnderflowException('None of the selected commands are supported by the supplied clients');
        }
        $weight = 0.0;
        foreach ($registry as $command) {
            $weight += $command->weight();
        }
        if ($weight <= 0.0) {
            throw new \UnderflowException('Supported commands must have a positive total weight');
        }
        $selector = new AliasTable($registry->commands());
        $arguments = $this->argumentConfiguration($clients, $configuration);
        if ($configuration->keySkew > 0.0 || $configuration->keyReadGroups !== []) {
            $arguments->setKeyAccess(new KeyAccessSampler(
                $seed,
                $configuration->keySkew,
                $configuration->keyReadGroups,
            ));
        }
        $saturationClients = array_values(array_filter(
            $executionClients,
            static fn (Redis|RedisCluster|Relay|Cluster $client): bool =>
                $client instanceof Relay || $client instanceof Cluster,
        ));
        if ($configuration->saturateChance > 0.0 && $saturationClients === []) {
            throw new \InvalidArgumentException(
                'Cache saturation requires at least one Relay\\Relay or Relay\\Cluster client',
            );
        }
        $cacheSaturator = $configuration->saturateChance > 0.0
            ? new CacheSaturator($arguments, $clientInvoker, invocationHook: $this->hooks)
            : null;

        $started = hrtime(true);
        $deadlineNanoseconds = null;
        if ($configuration->maxSeconds > 0.0) {
            $durationNanoseconds = (int) min(
                PHP_INT_MAX - $started,
                round($configuration->maxSeconds * 1e9),
            );
            $deadlineNanoseconds = (int) min(
                PHP_INT_MAX,
                $started + $durationNanoseconds,
            );
        }
        $steps = 0;
        $crossSlotSteps = 0;
        $saturationEvents = 0;
        /** @var list<InvocationOutcome> $saturationOutcomes */
        $saturationOutcomes = [];
        /** @var array<string, array{count: int, replies: array<string, int>, exceptions: array<string, int>}> $results */
        $results = [];
        /** @var array<string, array<int, true>> $falseReplyClients */
        $falseReplyClients = [];
        /** @var list<InvocationOutcome> $outcomes */
        $outcomes = [];
        /** @var array<int, int> $clientIndexes */
        $clientIndexes = [];
        foreach ($clients as $index => $runClient) {
            $clientIndexes[spl_object_id($runClient)] ??= $index;
        }

        Command::resetCapturedWarnings();
        Command::setDifferentialOracle($differentialOracle);
        Command::setLifecycleHooks($this->hooks);
        $warnings = [];
        $commandWarnings = [];
        $caughtDiagnostic = null;
        $statefulOutcomes = [];
        $consecutiveHookRejections = 0;
        /** @var array<string, list<Redis|RedisCluster|Relay|Cluster>> $eligible */
        $eligible = [];
        $runFailure = null;
        $scriptLogging = false;
        try {
            if ($configuration->scriptLog !== null) {
                ScriptLogger::init($configuration->scriptLog, [
                    'seed' => $seed,
                    'commands' => implode(',', $registry->names()),
                    'client-count' => count($clients),
                    'client-classes' => implode(',', array_map(static fn (object $client): string => $client::class, $clients)),
                    'php-version' => PHP_VERSION,
                    'phpredis-version' => phpversion('redis') ?: 'not-loaded',
                    'relay-version' => phpversion('relay') ?: 'not-loaded',
                    'invocation-mode' => $configuration->invocationMode->value,
                    'raw' => $configuration->raw,
                    'raw-chaos' => $configuration->rawChaos,
                    'max-value-bytes' => $configuration->maxValueBytes,
                    'deserialization-mutations' => $configuration->allowDeserializationMutations,
                    'deserialization-failure-chance' => $configuration->deserializationFailureChance,
                    'saturate-chance' => $configuration->saturateChance,
                    'saturate-steps' => $configuration->saturateSteps ?? 'keyspace',
                    'saturate-target' => $configuration->saturateTarget ?? 'disabled',
                    'saturate-mode' => $configuration->saturateMode->value,
                    'hooks' => implode(',', $this->hooks?->allIds() ?? []),
                ], $clients, invocationMode: $configuration->invocationMode);
                $scriptLogging = true;
                $this->hooks?->recordScriptSetup();
            }
            $relayStats?->sample();
            $statefulOutcomes = (new StatefulScenarioRunner($clientInvoker, $this->peers))->run(
                $executionClients,
                $configuration->scenarios,
                $seed,
            );
            while ($this->withinLimits($steps, $started, $configuration)) {
                if (Utilities::randomChance($configuration->deserializationFailureChance)) {
                    $failureClient = $executionClients[array_rand($executionClients)];
                    $statefulOutcomes[] = (new Stateful\DeserializationFailureScenario(
                        'deserialization-random', $clientInvoker,
                    ))->run($failureClient, mt_rand(), $clientIndexes[spl_object_id($failureClient)]);
                }
                $command = $selector->pick();
                $name = $command->name();
                $eligible[$name] ??= $this->eligibleClients(
                    $executionClients,
                    $command,
                    $configuration->raw,
                    $configuration->rawChaos,
                );
                $client = $eligible[$name][array_rand($eligible[$name])];
                $operations = self::operations(
                    $client,
                    $command,
                    $configuration->raw,
                    $configuration->rawChaos,
                );
                $operation = $operations[array_rand($operations)];

                /* Decide how this command's generated keys map onto cluster
                   hash slots before it builds any arguments. */
                $slotPolicy = $arguments->beginCommand($command, $operation !== 'normal');

                /* The step is only committed once hooks have let it through. */
                $sequence = $steps + 1;
                Command::setCapturedWarningCommand($name);
                Command::beginInvocation();
                $warningsBefore = Command::capturedWarnings();
                $modeBefore = $this->clientMode($client);
                $invocationStarted = hrtime(true);
                $differentialOracle?->beginStep($sequence, $name, $operation);
                $reply = null;
                $throwable = null;
                $duration = 0.0;
                $redisErrors = [];
                try {
                    $reply = $this->invoke($command, $operation, $client, $arguments);
                } catch (InvocationRejected) {
                    if (++$consecutiveHookRejections >= self::MAX_CONSECUTIVE_HOOK_REJECTIONS) {
                        throw new \UnderflowException(sprintf(
                            'Hooks rejected %d consecutive generated invocations; the selected workload may be impossible',
                            self::MAX_CONSECUTIVE_HOOK_REJECTIONS,
                        ));
                    }
                    continue;
                } catch (HookExecutionFailed $failure) {
                    throw $failure;
                } catch (\Throwable $caught) {
                    $throwable = $caught;
                } finally {
                    $duration = (hrtime(true) - $invocationStarted) / 1e9;
                    $redisErrors = Command::finishInvocationRedisErrors();
                    Command::setCapturedWarningCommand(null);
                    $differentialOracle?->finishStep();
                }

                $consecutiveHookRejections = 0;
                $steps = $sequence;
                if ($slotPolicy === SlotPolicy::CrossSlot) {
                    $crossSlotSteps++;
                }

                $results[$name] ??= ['count' => 0, 'replies' => [], 'exceptions' => []];
                $results[$name]['count']++;
                $replyType = null;
                if ($throwable === null) {
                    $replyType = ValueSummary::type($reply);
                    $results[$name]['replies'][$replyType] = ($results[$name]['replies'][$replyType] ?? 0) + 1;
                    if ($reply === false) {
                        $falseReplyClients[$name][spl_object_id($client)] = true;
                    }
                } else {
                    $exception = $throwable::class . ': ' . $throwable->getMessage();
                    $results[$name]['exceptions'][$exception] = ($results[$name]['exceptions'][$exception] ?? 0) + 1;
                }

                $clientIndex = $clientIndexes[spl_object_id($client)];
                $outcomes[] = $outcome = new InvocationOutcome(
                    sequence: $steps,
                    command: $name,
                    variant: null,
                    clientId: $client::class . '#' . $clientIndex,
                    clientIndex: $clientIndex,
                    clientClass: $client::class,
                    operation: $operation,
                    replyType: $replyType,
                    reply: $throwable === null ? ValueSummary::summarize($reply) : null,
                    redisErrors: $redisErrors,
                    warnings: WarningCollector::difference(
                        $warningsBefore,
                        Command::capturedWarnings(),
                    ),
                    exception: $throwable === null ? null : [
                        'class' => $throwable::class,
                        'message' => $throwable->getMessage(),
                        'code' => $throwable->getCode(),
                    ],
                    durationSeconds: $duration,
                    modeBefore: $modeBefore,
                    modeAfter: $this->clientMode($client),
                    slotPolicy: $slotPolicy->value,
                );

                $caughtDiagnostic = $outcome->matchingDiagnostic($configuration->catchPattern);
                if ($caughtDiagnostic !== null) {
                    break;
                }

                if ($cacheSaturator !== null
                    && Utilities::randomChance($configuration->saturateChance)) {
                    /** @var Relay|Cluster $saturationClient */
                    $saturationClient = $saturationClients[array_rand($saturationClients)];
                    Command::setDifferentialOracle(null);
                    try {
                        $batch = $cacheSaturator->run(
                            client: $saturationClient,
                            clientIndex: $clientIndexes[spl_object_id($saturationClient)],
                            sequence: $steps,
                            maxReads: $configuration->saturateSteps,
                            deadlineNanoseconds: $deadlineNanoseconds,
                            catchPattern: $configuration->catchPattern,
                            targetBytes: $configuration->saturateTarget,
                            mode: $configuration->saturateMode,
                        );
                    } finally {
                        Command::setDifferentialOracle($differentialOracle);
                    }
                    if ($batch['outcomes'] !== []) {
                        $saturationEvents++;
                        array_push($saturationOutcomes, ...$batch['outcomes']);
                    }
                    if ($batch['caughtDiagnostic'] !== null) {
                        $caughtDiagnostic = $batch['caughtDiagnostic'];
                        break;
                    }
                }

                if ($steps % self::RELAY_STATS_SAMPLE_INTERVAL === 0) {
                    $relayStats?->sample();
                }
            }
        } catch (\Throwable $throwable) {
            $runFailure = $throwable;
            throw $throwable;
        } finally {
            Command::setDifferentialOracle(null);
            Command::setLifecycleHooks(null);
            $registry->apply(
                static function (Command $command): void {
                    $command->setInvocationHook(null);
                },
            );
            $warnings = Command::finishCapturedWarnings();
            $commandWarnings = Command::capturedWarningsByCommand();
            if ($scriptLogging) {
                ScriptLogger::finish();
            }
            /* A sampling failure must not replace the throwable in flight. */
            if ($runFailure === null) {
                $relayStats?->sample();
            }
            /* Last: the clients are still connected and usable, but the run's
               own accounting is closed, so hook traffic is not counted. */
            $this->releaseClients($clients, $runFailure);
        }

        $elapsed = (hrtime(true) - $started) / 1e9;

        $serializedConfiguration = $configuration->jsonSerialize();
        $serializedConfiguration['hooks'] = $this->hooks?->metadata() ?? [
            'sources' => [],
            'ids' => [],
        ];

        return new TestResult(
            $seed,
            $steps,
            $elapsed,
            $results,
            $warnings,
            array_values($registry->names()),
            $this->environment($clients),
            $serializedConfiguration,
            $crossSlotSteps,
            $commandWarnings,
            $caughtDiagnostic,
            (new ProblematicCommandDetector())->detect(
                $results,
                $falseReplyClients,
                $serverCommands,
                $registry,
            ),
            $outcomes,
            $differentialOracle?->outcomes() ?? [],
            $statefulOutcomes,
            $relayStats?->statistics(),
            $saturationEvents,
            $saturationOutcomes,
            $this->hooks?->rejections() ?? [],
        );
    }

    /**
     * @param non-empty-list<Redis|RedisCluster|Relay|Cluster> $clients
     */
    private function announceClients(array $clients): void
    {
        if ($this->hooks === null || !$this->hooks->hasListeners(HookEvent::PostConstructor)) {
            return;
        }

        foreach ($clients as $index => $client) {
            $this->hooks->dispatchPostConstructor($client, $index);
        }
    }

    /**
     * Give preDestructor hooks a last crack at every client, even when one of
     * them fails. The first failure is thrown afterwards; later ones, and any
     * failure while the run itself is already failing, are only logged.
     *
     * @param non-empty-list<Redis|RedisCluster|Relay|Cluster> $clients
     */
    private function releaseClients(array $clients, ?\Throwable $runFailure): void
    {
        if ($this->hooks === null || !$this->hooks->hasListeners(HookEvent::PreDestructor)) {
            return;
        }

        $firstFailure = null;
        foreach ($clients as $index => $client) {
            try {
                $this->hooks->dispatchPreDestructor($client, $index);
            } catch (HookExecutionFailed $failure) {
                if ($runFailure === null && $firstFailure === null) {
                    $firstFailure = $failure;
                    continue;
                }
                Log::warning($failure->getMessage(), ['client' => $client::class]);
            }
        }

        if ($firstFailure !== null) {
            throw $firstFailure;
        }
    }

    /**
     * @param non-empty-list<Redis|RedisCluster|Relay|Cluster> $clients
     */
    private function relayStatsCollector(array $clients): ?RelayStatsCollector
    {
        foreach ($clients as $client) {
            if ($client instanceof Relay || $client instanceof Cluster) {
                return RelayStatsCollector::forRelay();
            }
        }

        return null;
    }

    /**
     * Differential mode deliberately uses an ordered pair: the first client
     * is the reference and the second is the Relay subject under test.
     *
     * @param non-empty-list<Redis|RedisCluster|Relay|Cluster> $clients
     */
    private function differentialOracle(
        array $clients,
        RunConfiguration $configuration,
        ClientInvoker $clientInvoker,
    ): ?DifferentialOracle {
        if (!$configuration->differential) {
            return null;
        }
        if (count($clients) !== 2) {
            throw new \InvalidArgumentException(
                'Differential mode requires exactly two clients: reference first, Relay subject second',
            );
        }

        $reference = $clients[0];
        $subject = $clients[1];
        if (!$subject instanceof Relay && !$subject instanceof Cluster) {
            throw new \InvalidArgumentException(
                'The second differential client must be Relay\\Relay or Relay\\Cluster',
            );
        }
        if ($reference === $subject) {
            throw new \InvalidArgumentException('Differential clients must be distinct instances');
        }

        $referenceIsCluster = $reference instanceof RedisCluster || $reference instanceof Cluster;
        $subjectIsCluster = $subject instanceof Cluster;
        if ($referenceIsCluster !== $subjectIsCluster) {
            throw new \InvalidArgumentException(
                'Differential clients must use the same standalone or cluster topology',
            );
        }

        return new DifferentialOracle(
            reference: $reference,
            subject: $subject,
            referenceIndex: 0,
            subjectIndex: 1,
            toleranceMilliseconds: $configuration->differentialToleranceMs,
            pollIntervalMilliseconds: $configuration->differentialPollIntervalMs,
            clientInvoker: $clientInvoker,
        );
    }

    /**
     * Read server capabilities without using them to filter the workload. A
     * failed lookup leaves that client's false-only commands unclassified
     * rather than risking a false positive.
     *
     * @param non-empty-list<Redis|RedisCluster|Relay|Cluster> $clients
     * @return array<int, ServerCommands|null>
     */
    private function serverCommands(array $clients): array
    {
        $commands = [];
        foreach ($clients as $client) {
            try {
                $commands[spl_object_id($client)] = ServerCommands::fromClient($client);
            } catch (\Throwable) {
                $commands[spl_object_id($client)] = null;
            }
        }

        return $commands;
    }

    /**
     * @param non-empty-list<Redis|RedisCluster|Relay|Cluster> $clients
     */
    private function argumentConfiguration(array $clients, RunConfiguration $configuration): FuzzConfig
    {
        $arguments = new FuzzConfig($clients[0]);
        $cluster = false;
        foreach ($clients as $client) {
            $cluster = $cluster || $client instanceof RedisCluster || $client instanceof Cluster;
        }

        return $arguments
            ->setCluster($cluster)
            ->setKeys($configuration->keys)
            ->setShards($configuration->shards)
            ->setMembers($configuration->members)
            ->setMinLen($configuration->minLength)
            ->setMaxLen($configuration->maxLength)
            ->setMaxValueBytes($configuration->maxValueBytes)
            ->setAllowDeserializationMutations($configuration->allowDeserializationMutations)
            ->setMaxKeys($configuration->maxKeysPerCommand)
            ->setMaxPrefixLen($configuration->maxPrefixLength)
            ->setWrongtype($configuration->wrongTypeChance)
            ->setCrossSlot($configuration->crossSlotChance);
    }

    private function withinLimits(int $steps, int $started, RunConfiguration $configuration): bool
    {
        if ($configuration->maxSteps > 0 && $steps >= $configuration->maxSteps) {
            return false;
        }

        return $configuration->maxSeconds <= 0.0
            || (hrtime(true) - $started) / 1e9 < $configuration->maxSeconds;
    }

    /**
     * @param non-empty-list<Redis|RedisCluster|Relay|Cluster> $clients
     * @return list<Redis|RedisCluster|Relay|Cluster>
     */
    private function eligibleClients(
        array $clients,
        Command $command,
        bool $raw,
        bool $rawChaos,
    ): array
    {
        return array_values(array_filter(
            $clients,
            static fn (Redis|RedisCluster|Relay|Cluster $client): bool =>
                self::operations($client, $command, $raw, $rawChaos) !== [],
        ));
    }

    /**
     * The surfaces this client can exercise the command through. A client is
     * eligible for a command exactly when there is at least one.
     *
     * @return list<'normal'|'raw'|'raw-chaos'>
     */
    private static function operations(
        Redis|RedisCluster|Relay|Cluster $client,
        Command $command,
        bool $raw,
        bool $rawChaos,
    ): array {
        $operations = [];
        if ($command instanceof FuzzInterface && method_exists($client, $command->name())) {
            $operations[] = 'normal';
        }
        if ($raw && $command instanceof FuzzRawInterface) {
            $operations[] = 'raw';
        }
        if ($rawChaos && !self::isLocal($command)) {
            $operations[] = 'raw-chaos';
        }

        return $operations;
    }

    private function invoke(
        Command $command,
        string $operation,
        Redis|RedisCluster|Relay|Cluster $client,
        FuzzConfig $arguments,
    ): mixed {
        return match (true) {
            $operation === 'raw-chaos' => $command->fuzzRawChaos($client, $arguments),
            $operation === 'raw' && $command instanceof FuzzRawInterface => $command->fuzzRaw($client, $arguments),
            $operation === 'normal' && $command instanceof FuzzInterface => $command->fuzz($client, $arguments),
            default => throw new \LogicException('Selected operation is not implemented by the command'),
        };
    }

    /* Client-side helpers (_compress, getOption, ...) have no server command,
       so raw chaos for them only ever produced "unknown command" errors. */
    private static function isLocal(Command $command): bool
    {
        return ($command->flags() & Command::LOCAL) !== 0;
    }

    private function clientMode(Redis|RedisCluster|Relay|Cluster $client): ?int
    {
        try {
            $mode = $client instanceof Relay || $client instanceof Cluster
                ? $client->getMode(true)
                : $client->getMode();

            return $mode;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param non-empty-list<Redis|RedisCluster|Relay|Cluster> $clients
     * @return array{php_version: string, phpredis_version: string|false, relay_version: string|false, clients: list<array<string, mixed>>}
     */
    private function environment(array $clients): array
    {
        return [
            'php_version' => PHP_VERSION,
            'phpredis_version' => phpversion('redis'),
            'relay_version' => phpversion('relay'),
            'clients' => array_map(fn (object $client): array => $this->clientDetails($client), $clients),
        ];
    }

    /** @return array<string, mixed> */
    private function clientDetails(Redis|RedisCluster|Relay|Cluster $client): array
    {
        $details = ['class' => $client::class];
        try {
            if ($client instanceof Redis || $client instanceof Relay) {
                $details['topology'] = 'standalone';
                if (@$client->isConnected()) {
                    $details['server'] = ['host' => $client->getHost(), 'port' => $client->getPort()];
                } else {
                    $details['server'] = ['host' => 'unknown', 'port' => 0];
                }
            } else {
                $details['topology'] = 'cluster';
                $details['servers'] = $client->_masters();
            }
            $details['serializer'] = $client->getOption(Redis::OPT_SERIALIZER);
            $details['compression'] = $client->getOption(Redis::OPT_COMPRESSION);
            $details['prefix'] = $client->getOption(Redis::OPT_PREFIX);
            if ($client instanceof RedisCluster || $client instanceof Cluster) {
                $option = $client::class . '::OPT_SLAVE_FAILOVER';
                if (defined($option)) {
                    /** @var int $id */
                    $id = constant($option);
                    $details['slave_failover'] = $client->getOption($id);
                }
            }
            if ($client instanceof Cluster) {
                $details['relay_cluster'] = RelayClusterOptions::describe($client);
            }
        } catch (\Throwable $throwable) {
            $details['introspection_error'] = $throwable->getMessage();
        }

        return $details;
    }

    /**
     * @param list<object> $clients
     * @return non-empty-list<Redis|RedisCluster|Relay|Cluster>
     */
    private function normalizeClients(array $clients): array
    {
        if ($clients === []) {
            throw new \InvalidArgumentException('At least one Redis client is required');
        }

        $normalized = [];
        foreach ($clients as $client) {
            if (!$client instanceof Redis
                && !$client instanceof RedisCluster
                && !$client instanceof Relay
                && !$client instanceof Cluster) {
                throw new \InvalidArgumentException('Unsupported client: ' . get_debug_type($client));
            }
            $normalized[] = $client;
        }

        return $normalized;
    }
}
