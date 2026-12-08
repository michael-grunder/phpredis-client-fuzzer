<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Hooks;

/**
 * Hook-argument options: the server's CHAOS preset, plus shared-proxy and
 * cluster simulation controls, which work in either mode. Manual fault
 * controls remain environment-driven.
 */
final readonly class EvilrespChaosOptions
{
    public bool $enabled;
    public int $minimum;
    public int $maximum;
    public string $hash;
    public bool $freshSeed;
    public bool $shared;

    /** @var list<string> DEBUG EVIL CLUSTER scenario candidates; OFF is a control. */
    public array $cluster;

    public ?int $clusterEvery;

    public const CLUSTER_SCENARIOS = [
        'OFF', 'STABLE', 'PARTIAL', 'FAILOVER', 'MANUAL_FAILOVER', 'REPLICAS', 'RESHARD', 'RANDOM',
    ];

    /** @param array<string, string> $arguments */
    public function __construct(array $arguments = [])
    {
        foreach ($arguments as $key => $value) {
            if (!in_array($key, [
                'mode', 'chaos_min', 'chaos_max', 'hash', 'fresh_seed', 'cluster', 'cluster_every', 'shared',
            ], true)) {
                throw new \InvalidArgumentException("Unknown evilresp hook argument: {$key}");
            }
        }
        $mode = strtolower($arguments['mode'] ?? 'manual');
        if (!in_array($mode, ['manual', 'chaos'], true)) {
            throw new \InvalidArgumentException('evilresp.mode must be manual or chaos');
        }
        $this->enabled = $mode === 'chaos';
        if (!$this->enabled && array_diff(array_keys($arguments), ['mode', 'cluster', 'cluster_every', 'shared']) !== []) {
            throw new \InvalidArgumentException('evilresp chaos_min, chaos_max, hash and fresh_seed require mode=chaos');
        }
        $this->freshSeed = self::boolean($arguments['fresh_seed'] ?? '0', 'fresh_seed');
        $this->shared = self::boolean($arguments['shared'] ?? '0', 'shared');
        $this->minimum = self::temperature($arguments['chaos_min'] ?? '5', 'chaos_min');
        $this->maximum = self::temperature($arguments['chaos_max'] ?? '75', 'chaos_max');
        if ($this->minimum > $this->maximum) {
            throw new \InvalidArgumentException('evilresp.chaos_min must not exceed chaos_max');
        }
        $this->cluster = array_values(array_filter(
            array_map(static fn (string $name): string => strtoupper(trim($name)), explode(',', $arguments['cluster'] ?? '')),
            static fn (string $name): bool => $name !== '',
        ));
        foreach ($this->cluster as $name) {
            if (!in_array($name, self::CLUSTER_SCENARIOS, true)) {
                throw new \InvalidArgumentException(
                    "evilresp.cluster contains an unknown scenario \"{$name}\"; expected "
                    . implode(', ', self::CLUSTER_SCENARIOS),
                );
            }
        }
        $every = $arguments['cluster_every'] ?? null;
        if ($every !== null && ($this->cluster === [] || preg_match('/\A[1-9]\d{0,9}\z/', $every) !== 1)) {
            throw new \InvalidArgumentException('evilresp.cluster_every must be a positive integer and requires cluster');
        }
        $this->clusterEvery = $every === null ? null : (int) $every;
        $this->hash = strtoupper($arguments['hash'] ?? 'BLAKE3');
        if (!in_array($this->hash, ['BLAKE3', 'TLSH'], true)) {
            throw new \InvalidArgumentException('evilresp.hash must be BLAKE3 or TLSH');
        }
    }

    private static function boolean(string $value, string $name): bool
    {
        $normalized = strtolower($value);
        if (!in_array($normalized, ['0', '1', 'false', 'true'], true)) {
            throw new \InvalidArgumentException(
                "evilresp.{$name} must be 0, 1, false or true",
            );
        }

        return in_array($normalized, ['1', 'true'], true);
    }

    /** Temperatures use hundredths, like the existing hook's percentages. */
    private static function temperature(string $value, string $name): int
    {
        if (preg_match('/\A\d+(?:\.\d{1,2})?\z/', $value) !== 1 || (float) $value > 100) {
            throw new \InvalidArgumentException("evilresp.{$name} must be in 0..100 with at most two decimal places");
        }

        return (int) round((float) $value * 100);
    }

    public function acceptsFingerprint(mixed $reply): bool
    {
        return is_string($reply) && ($this->hash === 'BLAKE3'
            ? preg_match('/\A[0-9a-f]{64}\z/i', $reply) === 1
            : ($reply === 'TNULL' || preg_match('/\A(?:T1)?[0-9a-f]{70}\z/i', $reply) === 1));
    }
}
