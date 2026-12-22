# Redis Client Tester

`mgrunder/redis-client-tester` tests PhpRedis and Relay clients with randomized
command workloads, differential checks, and stateful scenarios. Embed it in PHP
applications or use the CLI tools for stress campaigns, ASAN/Valgrind/`rr`
diagnostics, reproducer browsing, and command coverage and statistics.

Supported client classes are:

- `Redis`
- `RedisCluster`
- `Relay\Relay`
- `Relay\Cluster`

The package discovers 230+ command implementations and supports normal client
methods and raw-protocol variants where an implementation provides both.

> [!WARNING]
> The fuzzer mutates Redis. Some optional categories flush data, block, issue
> administrative commands, alter client state, or deliberately crash PHP. Use
> only an explicitly selected disposable Redis instance or cluster. Never expose
> the HTTP example publicly.

## Requirements and installation

- PHP 8.4 or newer
- PhpRedis (`ext-redis`)
- Relay (`ext-relay`) only when fuzzing Relay clients
- `ext-pcntl` for forked concurrent runs (`tester --forks`) and SAPI server supervision

```bash
composer require mgrunder/redis-client-tester
```

Before the repository is published to Packagist, add it to a neighboring
project as a Composer path repository:

```bash
composer config repositories.redis-client-tester path ../redis-client-tester
composer require mgrunder/redis-client-tester:@dev
```

### Migrating from the previous name

Replace `mgrunder/phpredis-command-fuzzer` with `mgrunder/redis-client-tester`
and the `Mgrunder\PhpredisCommandFuzzer` namespace with
`Mgrunder\RedisClientTester`. Rename `Fuzzer` to `Tester`, `FuzzResult` to
`TestResult`, `Http\FuzzerEndpoint` to `Http\TesterEndpoint`, and
`Cli\FuzzKillerApplication` to `Cli\ClientKillerApplication` in your code.

The main binary is now `bin/tester`. Companion binaries drop the
`redis-client-tester-` prefix: `bin/coercive`, `bin/killer`, `bin/harness`,
`bin/sapi`, `bin/asan`, `bin/repros`, `bin/diff`, `bin/commands`,
`bin/coverage`, `bin/subscribe`, and `bin/commandstats`. Update shell
scripts and process-manager commands, then run `composer install` to refresh
autoloading. The old package names, classes, and binary names have no aliases.
Fuzz-specific command interfaces such as `FuzzInterface` keep their names.

Existing logs and reproducers are not rewritten. Older replay scripts that
import package classes or serialize package objects need the matching old
checkout, or a separately migrated copy. The differential generator retains its
original seed salt so the rename does not change its random sequence.

## Quickstart: use an application-owned client

Passing an existing client is the preferred integration. The fuzzer uses its
current connection, serializer, compression, prefix, authentication, and
topology settings.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Mgrunder\RedisClientTester\Tester;
use Mgrunder\RedisClientTester\RunConfiguration;

// Fetch this from your application's container in real projects.
$redis = new Redis();
$redis->connect('127.0.0.1', 6379);

$result = (new Tester())->run(
    [$redis],
    new RunConfiguration(
        maxSteps: 100,
        seed: 123456,
        commands: ['get*', 'set', 'h*'],
    ),
);

echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
```

The same call accepts a mixed client list, for example `[$redis, $relay]`. A
command runs only on a selected client that exposes the normal method, can
execute that command through its structured raw-protocol implementation, or
has `rawCommand()` when raw chaos is enabled. `rawChaos` adds a third operation
which keeps the selected command name (and cluster routing argument)
deterministic while filling the remaining argument positions with seeded,
arbitrary scalar values. Local client helpers (`@local`, such as `_compress` or
`getOption`) have no server command and never take the raw-chaos operation.

The normal `rawcommand` workload is enabled by default and sends only the fixed
unknown name `REDIS-CLIENT-TESTER-NO-SUCH-COMMAND`, with no server arguments.
It exercises error replies and queue-time transaction rejection without
`--raw` or `--raw-chaos`; cluster clients receive a separate routing key.
Errors, warnings, and exceptions retain their normal diagnostic handling.
Use `--commands=-rawcommand` to exclude it. With `--raw`, this catalog entry
also retains its existing argument-count fuzzing of a small command allowlist.

`close` and `pclose` explicitly reconnect a standalone `Relay\Relay` with its
original endpoint, timeouts, and credentials, because Relay, unlike PhpRedis,
does not reconnect lazily after `close()`.
`TestResult::$outcomes` contains one `InvocationOutcome` for every scheduled
step. Each outcome attributes the command, client index/class, normal, raw, or
raw-chaos operation, reply, Redis errors, PHP warnings, exception, duration,
client mode, and slot policy. `variant` is currently `null` until commands
expose the named cases described in the robustness plan.

Reply values are safe to persist in JSON: strings use a base64 preview plus a
SHA-256 digest, while arrays are depth- and item-limited. Aggregate command
counts remain available in `TestResult::$commands`, and
`TestResult::$commandWarnings` exposes warning counts keyed by command.

Runs containing either `Relay\Relay` or `Relay\Cluster` also sample the global
`Relay\Relay::stats()` counters before the workload, after every 100 commands,
and at the end. `TestResult::$relayStats` reports the latest hit, miss, OOM, and
memory counters together with the highest observed active and used memory. When
the loaded Relay build exposes an `evictions` counter it is reported as well;
older builds simply omit it. Human-readable output prints these and the other
summary counters with thousands separators, while JSON output keeps raw
integers.

Human-readable summaries normalize known volatile diagnostic fields before
counting unique messages. For example, generated stream keys in `NOGROUP`
errors are displayed as `'<key>'`, and changing Lua hashes or source line
numbers do not split one failure class into many rows. This affects aggregation
only: `TestResult::$outcomes` retains the exact warning, Redis error, and
exception text for reproduction. Normalization rules are deliberately narrow
and live in `DiagnosticNormalizer`.

## Hooks

Hooks come in two kinds. *Invocation hooks* gate what the fuzzer is about to
do, and *lifecycle hooks* observe what it did. Both are loaded from the same
trusted `--hook` files, or registered directly on a `HookRegistry`.

### Invocation hooks

Trusted PHP hook files can allow, reject, or replace generated client
invocations immediately before reproduction logging and client dispatch. This
provides a final safety boundary regardless of which randomized branch produced
the arguments. Load one or more files explicitly with repeatable `--hook`
options:

```bash
bin/tester \
    --include=local \
    --hook=hooks/no-msgpack.php \
    --steps=100000
```

The included `hooks/no-msgpack.php` example prevents any `setOption()` argument
tuple that PhpRedis or Relay would coerce to
`setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_MSGPACK)`. It registers
nothing when the loaded PhpRedis does not define the optional msgpack constant.
It uses symbolic constants rather than numeric values so it remains correct
across extension builds. Invocation hooks do not wrap initial `ClientFactory`
configuration, so pair this hook with the default `--serializer=none` or an
explicit `--serializer=none,php,igbinary,json` subset when startup selection is
randomized.

The included `hooks/clamp-read-timeout.php` example keeps the workload from
disabling its own read timeout. `setoption` generates huge floats, huge
integers, strings and `null` for `Redis::OPT_READ_TIMEOUT`, and both extensions
read those as "wait forever": one such step leaves every later reply unbounded,
so a server that never answers hangs until an external supervisor intervenes
rather than raising after `--read-timeout` seconds. The hook rewrites only the
values that would leave the socket unbounded, so the option is still exercised
and values already inside the band pass through untouched. The band defaults to
0.0005-1.5 seconds and can be moved with the `FUZZ_MIN_READ_TIMEOUT` and
`FUZZ_MAX_READ_TIMEOUT` environment variables; `FUZZ_READ_TIMEOUT_CLAMP_VERBOSE=1`
logs every rewrite to stderr.
The same file registers `clamp-backoff`, which caps `OPT_BACKOFF_BASE` and
`OPT_BACKOFF_CAP` at `FUZZ_MAX_BACKOFF_MS` milliseconds (default 500). A random
backoff near 1e9 ms is accepted, and the next reconnect after a dropped
connection would otherwise sleep for days. Values the extension rejects itself
pass through unchanged.

A hook file may return a callable that accepts a `HookRegistry`, or a single
hook object whose registration ID is derived from the filename. An object is
registered under every surface it implements, so one object can be both an
`InvocationHook` and a lifecycle hook. The registry form can declare several
hooks. Safety policies should use
`addGuard()` so they inspect the final arguments after every ordinary hook has
had an opportunity to replace them:

```php
<?php

use Mgrunder\RedisClientTester\Hooks\HookDecision;
use Mgrunder\RedisClientTester\Hooks\HookRegistry;
use Mgrunder\RedisClientTester\Hooks\InvocationHook;
use Mgrunder\RedisClientTester\Hooks\PendingInvocation;

return static function (HookRegistry $hooks): void {
    if (!defined('Redis::SERIALIZER_MSGPACK')) {
        return;
    }

    $hooks->addGuard(
        'no-msgpack-serializer',
        new readonly class(
            Redis::OPT_SERIALIZER,
            constant('Redis::SERIALIZER_MSGPACK'),
        ) implements InvocationHook {
            public function __construct(
                private int $serializerOption,
                private int $msgpackSerializer,
            ) {
            }

            public function beforeInvocation(PendingInvocation $call): HookDecision
            {
                if (strcasecmp($call->method, 'setOption') !== 0
                    || count($call->arguments) < 2
                    || $this->integerValue($call->arguments[0]) !== $this->serializerOption
                    || $this->integerValue($call->arguments[1]) !== $this->msgpackSerializer) {
                    return HookDecision::allow();
                }

                return HookDecision::reject('Value would select the msgpack serializer');
            }

            private function integerValue(mixed $value): int
            {
                return is_object($value) ? 1 : (int) $value;
            }
        },
    );
};
```

For dynamic behavior, implement `InvocationHook` and register it with
`$hooks->add($id, $hook)`. Its `beforeInvocation(PendingInvocation $call)`
method returns `HookDecision::allow()`, `HookDecision::reject($reason)`, or
`HookDecision::replace($arguments)`. Replacements are passed to subsequent
hooks in registration order; the first rejection wins. Guards registered with
`$hooks->addGuard($id, $guard)` then inspect the final invocation and may allow
or reject it, but may not replace its arguments. Hook source paths and
SHA-256 hashes are reported under `configuration.hooks`, while rejection counts
and reasons are reported under `hook_rejections`. Rejected candidates consume
seeded randomness but do not consume the executed-step budget. Ten thousand
consecutive rejections fail the run as an impossible workload.

Configure hooks with repeatable `--hook-arg HOOK.KEY=VALUE` options in either
fuzzer binary. `HOOK` is the resolved hook filename without `.php` (letters,
digits, underscores and hyphens); `KEY` uses the same characters. Arguments
are associated by name, independent of CLI ordering. Duplicate keys, unknown
hook names and names matching multiple loaded files are errors. Values stay
strings, including empty strings, commas, spaces and additional `=` signs;
quote them as needed for your shell. Each hook validates its own keys and values.

The loader passes only that file's arguments as the factory's second parameter:

```php
return static function (HookRegistry $hooks, array $arguments): void {
    $hooks->add('my-hook', new MyHook($arguments));
};
```

Existing factories accepting only the registry still work. A file returning
an object directly can use the local `$arguments` array when constructing it.
Arguments are recorded under `configuration.hooks.sources[].arguments` when
nonempty, so they are visible in reports; avoid passing secrets. Embedded
callers can use `HookLoader::load($paths, ['my-hook' => ['key' => 'value']])`.
Reproducing a run requires the same hook arguments as well as its seed and files.

Embedded callers can construct a `HookRegistry` directly and pass it to
`new Tester($hooks)`. Hook files execute arbitrary PHP and are never discovered
or loaded automatically; only load files you trust.

### Relay adaptive cache hook

Load `hooks/adaptive.php` to enable Relay's adaptive count-min-sketch cache:

```bash
bin/tester --client=relay --hook=hooks/adaptive.php \
    --hook-arg adaptive.width=12288 --hook-arg adaptive.depth=6
```

The hook calls `setOption(Relay\Relay::OPT_ADAPTIVE_CACHE, $options)` in
`postConstructor`, after `ClientFactory` connects, for each `Relay\Relay` or
`Relay\Cluster` client. It skips PhpRedis clients and fails clearly if Relay
lacks the option or rejects the settings. Embedded callers must supply connected
clients. Arguments are validated when the hook loads, before connection:

| Argument | Accepted values | Default |
| --- | --- | --- |
| `adaptive.width` | Integer, 512–2147483647; Relay rounds up to a power of two | 12288 (effective width 16384) |
| `adaptive.depth` | Integer, 1–8 | 6 |
| `adaptive.enabled` | `true`, `false`, `1`, `0` | `true` |
| `adaptive.minEvents` | Integer, -2147483648–2147483647 | Relay's `relay.adaptive_cache.min_events` setting (normally 10) |
| `adaptive.minRatio` | Finite number ≥ 0, passed as a PHP float | Relay's `relay.adaptive_cache.min_ratio` setting (normally 5) |
| `adaptive.formula` | `pure` or `scaled` (case insensitive) | Relay's default, `scaled` |

Both dimensions are always supplied, so either can be overridden independently.
These names and bounds follow Relay's `relaySetAdaptiveCacheOptions()` in
`src/relay.c` and `src/cms.h`. The sketch is shared with later clients for the
same endpoint (or cluster); its dimensions cannot be changed once allocated
until the PHP process restarts. The hook applies the requested policy to every
client it sees. Relay's warnings remain visible, including dimension conflicts.
The setup calls are included in `--script-log`; replay with the same Relay INI
settings when leaving thresholds at their defaults.

### Lifecycle events

Lifecycle hooks observe the run. They cannot reject or rewrite anything, so
they never change which commands execute or what the fuzzer reports. Four
events are available:

| Event | Payload | When |
| --- | --- | --- |
| `postConstructor` | `ClientEvent` | Once per client object, before the fuzzer inspects or uses it |
| `preCommand` | `PendingInvocation` | Immediately before each client call, with the final arguments |
| `postCommand` | `CompletedInvocation` | After each client call, with its reply or the throwable it raised |
| `preDestructor` | `ClientEvent` | When the fuzzer is finished with a client, while it is still connected and usable |

`ClientEvent` carries the client itself plus its position in the run's client
list; `isCluster()` and `isRelay()` are conveniences, and hook code is free to
type-check `Redis`, `RedisCluster`, `Relay\Relay`, and `Relay\Cluster`
directly. `preDestructor` is not a PHP destructor: it runs while the client is
still fully usable, which is the point of the event. `preCommand` and
`postCommand` do not fire for an invocation an invocation hook rejected, and
`postCommand` fires for a failed call with `$throwable` set and `$result`
null.

Register closures with `onPostConstructor()`, `onPreCommand()`,
`onPostCommand()`, and `onPreDestructor()`, or register an object implementing
any combination of `PostConstructorHook`, `PreCommandHook`, `PostCommandHook`,
and `PreDestructorHook` with `addLifecycleHook($id, $hook)`. IDs must be unique
per event. A listener that throws aborts the run with `HookExecutionFailed`
naming the event and ID, except a `preDestructor` failure while a run is
already failing, which is logged so it cannot mask the original throwable.

```php
<?php

use Mgrunder\RedisClientTester\Hooks\ClientEvent;
use Mgrunder\RedisClientTester\Hooks\CompletedInvocation;
use Mgrunder\RedisClientTester\Hooks\HookRegistry;

return static function (HookRegistry $hooks): void {
    $hooks->onPostConstructor('note-client', static function (ClientEvent $event): void {
        fwrite(STDERR, "client {$event->clientIndex}: {$event->client::class}\n");
    });

    $hooks->onPostCommand('slow-calls', static function (CompletedInvocation $call): void {
        if ($call->durationSeconds > 0.25) {
            fwrite(STDERR, "{$call->method} took {$call->durationSeconds}s\n");
        }
    });

    $hooks->onPreDestructor('final-info', static function (ClientEvent $event): void {
        // The client is still connected here, so it can still be queried.
        $info = $event->isCluster() ? 'cluster' : 'standalone';
        fwrite(STDERR, "done with {$event->client::class} ({$info})\n");
    });
};
```

`hooks/lifecycle-example.php` registers all four events and carries commented
out variants of the noisier things each one is good for: tracing every call,
asserting on a reply, configuring a client before the workload starts, and
inspecting the server once the run is over. Load it with
`--hook=hooks/lifecycle-example.php`.

`postConstructor` fires once per client object. Clients built by
`ClientFactory` are announced there, so a CLI run sees a client before its
options are exercised; clients an embedded caller passes to `Tester::run()` are
announced at the start of the run. A client handed to both is still announced
once. `preDestructor` fires at the end of every `Tester::run()`, after the
run's own accounting is closed, so commands a hook issues are not counted in
the report.

Every call routed through `Command::exec()`, `execRaw()`, or `cmd()` raises the
command events, including cache saturation traffic. SCAN, HSCAN, SSCAN and ZSCAN
use the same hook and diagnostic path through `cmdArguments()`, which preserves
their by-reference cursor even when a hook replaces the arguments. Pre-command
hooks see the input cursor; post-command hooks see its value after the call.
Stateful scenarios and auxiliary oracle reads use the invocation recorder and
do not raise command events. `preCommand` listeners run before the call is
written to `--script-log`, so anything a listener issues through the client
itself lands in the reproduction script ahead of the call, in the order the
server saw it.

Registered lifecycle IDs are reported under `configuration.hooks.listeners`.
Events with no listeners cost one null check per invocation, so an unhooked run
is unaffected.

### Seeded randomness for hooks

A hook that makes random choices must make the same choices when a run is
repeated with its `--seed`, or the failure it helped provoke cannot be
reproduced. `HookRegistry::randomizer(string $stream)` provides that: it returns
a `Random\Randomizer` derived from the run seed and the stream name, so the
same seed and name always yield the same sequence. Each stream is independent
of every other stream and of the catalog's global `mt_rand()` sequence, so a
hook drawing from its own stream neither changes the commands the fuzzer
generates nor sees different values when another hook is loaded alongside it.
The generator is memoized per stream until the registry is reseeded.

```php
return static function (HookRegistry $hooks): void {
    $hooks->onPostConstructor('pick-a-mode', static function (ClientEvent $event) use ($hooks): void {
        $modes = ['MUTATE', 'OVERFLOW', 'RANDOM'];
        $mode = $modes[$hooks->randomizer('my-hook')->getInt(0, count($modes) - 1)];
        // ... configure $event->client for $mode ...
    });
};
```

`Tester::run()` seeds the registry with the run seed before it announces
clients, and the CLI seeds it with the same seed before `ClientFactory` builds
them, so `postConstructor` hooks draw reproducible values too; a forked child
reseeds with its own seed before re-creating its clients. Embedded callers that
announce clients through `ClientFactory` ahead of a run call
`$hooks->setSeed($seed)` themselves, and `$hooks->seed()` reports the current
seed. Drawing before any seed is set throws rather than silently producing
unseeded values. Hook files that return a callable receive the registry; the
object forms do not, so a hook that needs randomness uses the callable form.

### Fuzzing through evilresp

[evilresp](https://github.com/michael-grunder/evilresp) is a RESP proxy that
can be told, per connection, to return deterministic random frames, mutate the
upstream's replies, target individual length headers, truncate or fragment
responses, append unsolicited replies, close or reset connections, explicitly
stall replies, or lie about cluster slot ownership.
`hooks/evilresp.php` arms it for every client the
fuzzer uses:

```bash
evilresp --proxy 127.0.0.1:6379 --listen 127.0.0.1:6390
bin/tester --port=6390 --seed=123 --hook=hooks/evilresp.php
```

For the simpler server-side `DEBUG CHAOS` preset:

```bash
bin/coercive --port=6390 --seed=123 \
    --hook hooks/evilresp.php \
    --hook-arg evilresp.mode=chaos \
    --hook-arg evilresp.chaos_min=5 \
    --hook-arg evilresp.chaos_max=75
```

`mode` accepts `manual` (the existing default) or `chaos`. In chaos mode,
`chaos_min` and `chaos_max` default to 5 and 75. The hook draws one temperature
per run from this inclusive range, in hundredths, then sends
`DEBUG CHAOS <temperature> SEED <run-seed> HASH BLAKE3` on each connection.
Bounds must lie in 0–100 with at most two decimal places; equal bounds select
a fixed temperature, and both zero disables all faults. `evilresp.hash=TLSH`
selects TLSH instead of BLAKE3. Bounds and hash require `mode=chaos`.

CHAOS requires a supporting evilresp build and uses its expansion of temperature
into fault settings. It accepts the returned output fingerprint (including
TLSH's `TNULL`), then snapshots `DEBUG EVIL STATUS` for reconnect checks.
Re-arming uses the same temperature and seed. The concrete CHAOS command is
written to `--script-log`; the output fingerprint describes traffic so far,
not the configuration. Seed/reset, probing, verbosity, canonicalization and
include/exclude environment settings below still apply. Manual mode,
probability, topology and generator/framing/transport environment controls are
ignored in chaos mode so they cannot override the preset. `MODE RESET` still
runs once per run unless `EVILRESP_RESET=0` is set.

To use a fresh proxy seed on every arm attempt (including reconnects and each
cluster node), add `--hook-arg=evilresp.fresh_seed=1`. This chaos-only option
defaults to `0`; it also accepts `true` and `false`. Seeds come from a separate
deterministic random stream based on the run seed, or `EVILRESP_SEED` when set.
The same base seed and sequence of arming attempts reproduce the same seeds;
timing-dependent reconnects can change which commands see each seed. The
temperature stays fixed for the run, and an unchanged STATUS check does not
draw a seed or re-arm. Concrete seeds, including initial per-node seeds, are
preserved in `--script-log`; with this option the summary's `seed` names the
sequence base.

To test cluster clients against valid but evolving topologies (slot holes,
failovers in progress, loading replicas, migrations answered with
`ASK`/`MOVED`/`TRYAGAIN`), add `--hook-arg=evilresp.cluster=RANDOM`. It takes a
comma list of `STABLE`, `PARTIAL`, `FAILOVER`, `MANUAL_FAILOVER`, `REPLICAS`,
`RESHARD`, `RANDOM` and `OFF`, and draws one per run. Optionally add
`--hook-arg=evilresp.cluster_every=N` to set how many commands each stage lasts
(the proxy's default is 100). The option works in both modes. Once per run,
the hook sends `DEBUG EVIL CLUSTER SCENARIO <name> SEED <n>` from the first
cluster connection it arms, with the seed drawn from the run seed. The scenario
applies to the whole proxy process, and its timeline counts from the command
index that `MODE RESET` zeroes. By default each job therefore needs its own
proxy, and the hook refuses `evilresp.cluster` when `EVILRESP_RESET=0`. Add
`--hook-arg=evilresp.shared=1` (also accepts `0`, `true`, `false`; works in
either mode, with or without `evilresp.cluster`) to share one proxy across
concurrent jobs: it skips `MODE RESET` so jobs do not drop each other's
connections, and permits `evilresp.cluster` when replay comes from outside the
proxy (for example `bin/harness --rr`). Combining `evilresp.shared=1` with a
non-zero `EVILRESP_RESET` is rejected. Use `mode=chaos` with `chaos_min=0` and
`chaos_max=0` to run the simulation with no other faults.

Point the fuzzer at the proxy, not at the upstream server; the hook fails at
arming if the target answers `DEBUG EVIL` like a plain Redis or Valkey. The
mode and probabilities are drawn once per run from
`$hooks->randomizer('evilresp')`, the proxy is seeded with the run seed, and its
command index is reset once per run, so the same `--seed`, hook file and
environment and evilresp build replay the same proxy behavior as long as the fuzzer is the proxy's
only client. The chosen plan is printed to stderr as `evilresp: seed=... mode=...
probability=...` and written into `--script-log` along with every `DEBUG EVIL`
the hook sends.

evilresp reserves `DEBUG PROTOCOL` for per-connection fingerprints. The hook
translates the catalog's Redis `DEBUG PROTOCOL <type>` probes into
`DEBUG PROTOCOL <IN|OUT> <BLAKE3|TLSH>`, choosing both arguments from a separate
seeded hook stream and preserving cluster routing. The concrete query is
recorded in `--script-log`. Existing fingerprint queries and other raw argument
shapes pass through unchanged; without this hook, Redis's protocol probes
keep their usual behavior.

`DEBUG EVIL` state belongs to a proxy connection, and both PhpRedis and Relay
reconnect silently after a corrupt reply without reporting it, so the hook asks
the proxy: before a command it re-checks `DEBUG EVIL STATUS` on a client whose
previous call threw, which connected or closed, or which has run
`EVILRESP_PROBE_INTERVAL` commands since the last check, and re-arms whatever
answers with a different configuration. Cluster clients are checked on every
master `_masters()` reports; a node the client has given up on is retried after
a cooldown, and only a client none of whose connections answers, repeatedly,
aborts the run. Nothing is sent while the client is inside MULTI or a pipeline.

In manual mode, the environment selects what the plan is drawn from (all optional):
`EVILRESP_MODES` (default `MUTATE,OVERFLOW,RANDOM`; `OFF` is allowed as a
control), `EVILRESP_PROBABILITY` and `EVILRESP_TOPOLOGY` as a fixed percentage
or a `MIN-MAX` range (defaults `1-25` and `0-10`; topology is only sent to
cluster clients), `EVILRESP_CANONICALIZE`, `EVILRESP_INCLUDE`, `EVILRESP_EXCLUDE`
(added to evilresp's own defaults), `EVILRESP_SEED` to override the proxy seed,
`EVILRESP_RESET=0` to skip `MODE RESET` on a proxy shared with other clients,
`EVILRESP_PROBE_INTERVAL` (default 50, 0 disables periodic checks), and
`EVILRESP_VERBOSE=1` to log every exchange.

The hook also supports the following controls. Values are case-insensitive;
invalid settings fail when the hook loads. These defaults are sent explicitly
on every arming, including after reconnection, because `MODE RESET` preserves
them. Use an evilresp build supporting `STRATEGY`, `MUTATIONS`, `GENERATOR`,
`FRAMING`, and `TRANSPORT FAULT/AT/DURATION`; older builds will reject the setup.

| Environment variable | Values | Default |
| --- | --- | --- |
| `EVILRESP_STRATEGY` | `PRESERVE` scalar types/containers, or `REPLACE` whole frames | `PRESERVE` |
| `EVILRESP_MUTATIONS` | At most `ONE` RESP mutation per reply, or `MANY` | `MANY` |
| `EVILRESP_GENERATOR_PROTOCOL` | `RESP2`, `RESP3` | `RESP2` |
| `EVILRESP_GENERATOR_CORPUS` | `BOUNDARY`, `RANDOM` | `BOUNDARY` |
| `EVILRESP_GENERATOR_VIOLATIONS` | `OFF`, `ON` | `OFF` |
| `EVILRESP_FRAMING` | `AUTO`, `OFF`, `LENGTH` | `AUTO` |
| `EVILRESP_FRAMING_PROBABILITY` | Percentage or `MIN-MAX` range; requires `LENGTH` | `100` |
| `EVILRESP_FRAMING_TARGET` | `ANY`, `root`, or a nested path such as `root.0.value.2`; requires `LENGTH` | `ANY` |
| `EVILRESP_FRAMING_KIND` | `RANDOM`, `SHORTER`, `LONGER`, `NEGATIVE`, `BOUNDARY`, `OVERFLOW`; requires `LENGTH` | `RANDOM` |
| `EVILRESP_TRANSPORT` | `OFF`; cannot accompany transport options below | Unset |
| `EVILRESP_TRANSPORT_TRUNCATE` | `OFF`, `RANDOM`, or unsigned byte offset (`0` sends immediate EOF) | `OFF` |
| `EVILRESP_TRANSPORT_EXTRA` | Number of unsolicited `+EVILRESP` replies, `0`–`16` | `0` |
| `EVILRESP_TRANSPORT_CHUNKS` | `OFF`, `RANDOM`, or up to 64 strictly increasing positive byte offsets, e.g. `1,3,4` | `OFF` |
| `EVILRESP_TRANSPORT_FAULT` | Comma-separated candidates: `OFF`, `CLOSE`, `RESET`, `STALL`; one drawn per run | `OFF,CLOSE,RESET`; `OFF` when truncation is enabled |
| `EVILRESP_TRANSPORT_AT` | Comma-separated candidates: `BEFORE`, `AFTER`, `REPLY`, `RANDOM`, or unsigned byte offsets; one drawn per run | `BEFORE,AFTER,REPLY,RANDOM`; `AFTER` when all fault candidates are `OFF` |
| `EVILRESP_TRANSPORT_DURATION` | Stall duration in milliseconds, `1`–`3600000`; requires a `STALL` candidate | `10000` |
| `EVILRESP_TRANSPORT_PROBABILITY` | Independent percentage or `MIN-MAX` range | `1-5` with any enabled fault candidate; otherwise `100` |

The default hook plan now samples connection faults, including a fault-free
`OFF` choice. `CLOSE` sends an orderly EOF; `RESET` aborts the TCP connection.
Neither deliberately delays replies. Stalls are excluded unless you explicitly
include `STALL` in `EVILRESP_TRANSPORT_FAULT`; after the configured duration the
proxy closes rather than resuming the reply. Client write-side EOF can end a
stall early. `RESET` requires TCP: on Unix sockets select `OFF,CLOSE` instead.

`AT BEFORE` fails before forwarding the command, `AFTER` obtains the reply
but sends none of it, and `REPLY` sends the full reply before terminating the
connection. `AT RANDOM` lets the proxy select a byte offset deterministically;
a numeric offset sends that many bytes first (an offset beyond the reply skips
the fault). A retry after upstream execution can repeat a write.

`EVILRESP_TRANSPORT=OFF` disables all transport faults.
`EVILRESP_TRANSPORT_FAULT=OFF` disables only the new connection faults.
Explicit truncation suppresses the default connection-fault selection;
combining enabled `FAULT` candidates with enabled `TRUNCATE` is rejected, so
use `AT` for fault offsets. Setting extra or chunks enables those delivery
effects alongside the selected connection fault. `TRANSPORT_PROBABILITY`
controls their independent selection too. Byte offsets
and path indexes accept unsigned 64-bit decimal integers. Ranges are drawn
once per run to hundredths of a percent from a separate
`$hooks->randomizer('evilresp-options')` stream; reconnects reuse the drawn
values, including the chosen fault and failure point. The full plan appears
in stderr and the script log, and STATUS checks verify every new setting.

`STRATEGY`, `MUTATIONS`, and `FRAMING` affect `MUTATE` and `OVERFLOW`.
With `MUTATIONS=ONE`, an explicit length fault gets the first chance at the
single mutation; if it does not apply, value mutation is attempted.
`EVILRESP_PROBABILITY=0` therefore still permits explicit length faults.
`RANDOM` always generates eligible replies and ignores the mode probability.
`MODE OFF` disables RESP mutation; topology and transport remain independent.
Use `EVILRESP_TOPOLOGY=0` and `EVILRESP_TRANSPORT=OFF` to disable those too.
Generator protocol selection does not negotiate `HELLO` or translate upstream
types. `GENERATOR_VIOLATIONS=OFF` still permits framing faults; use
`FRAMING=OFF` to test correctly framed values. Chunk offsets control proxy
writes, which TCP may combine or split before the client reads them.

For example, target only a nested length header through your disposable proxy:

```bash
EVILRESP_MODES=MUTATE EVILRESP_PROBABILITY=0 EVILRESP_TOPOLOGY=0 \
EVILRESP_MUTATIONS=ONE EVILRESP_FRAMING=LENGTH \
EVILRESP_FRAMING_TARGET=root.0 EVILRESP_FRAMING_KIND=LONGER \
bin/tester --port=6390 --seed=123 --commands=mget --hook=hooks/evilresp.php
```

To exercise EOF and fragmentation independently of RESP mutation:

```bash
EVILRESP_MODES=OFF EVILRESP_TOPOLOGY=0 EVILRESP_TRANSPORT_TRUNCATE=RANDOM \
EVILRESP_TRANSPORT_CHUNKS=1,3,4 EVILRESP_TRANSPORT_PROBABILITY=5-20 \
bin/tester --port=6390 --seed=123 --commands=get --hook=hooks/evilresp.php
```

To exercise connection failures with valid upstream replies:

```bash
EVILRESP_MODES=OFF EVILRESP_TOPOLOGY=0 EVILRESP_FRAMING=OFF \
EVILRESP_TRANSPORT_FAULT=CLOSE,RESET EVILRESP_TRANSPORT_PROBABILITY=1-5 \
bin/tester --port=6390 --seed=123 --commands=get --hook=hooks/evilresp.php
```

To explicitly test timeouts, use `EVILRESP_TRANSPORT_FAULT=STALL
EVILRESP_TRANSPORT_AT=AFTER EVILRESP_TRANSPORT_DURATION=30000` in that command.
Stalling can slow a stress run considerably.

Expect the report to be full of
exceptions and wrong replies; that is the proxy doing its job, and what the
run is for is the crashes, hangs and leaks the harness captures. `--forks`
shares one proxy command index between children and is not reproducible
through evilresp. Relay's client-side cache is invalidated by asynchronous
server pushes, so two Relay runs with the same seed can differ in which
replies were served from the cache and therefore in what reached the proxy;
PhpRedis runs replay exactly.

## CLI

Composer installs `vendor/bin/tester`,
`vendor/bin/coercive`, `vendor/bin/killer`,
`vendor/bin/harness`, `vendor/bin/sapi`,
`vendor/bin/diff`,
`vendor/bin/asan`, `vendor/bin/repros`,
`vendor/bin/subscribe`,
`vendor/bin/commands`,
`vendor/bin/coverage`, and `vendor/bin/commandstats`.
The fuzzer's generic `--client` option selects one or more concrete client
types. Append `:COUNT` to create multiple instances of a type; the count
defaults to one and the total is limited to 10,000 clients. Each step selects
one eligible instance at random, so `--steps` remains the total number of
sequential operations rather than a per-client or parallel-operation count. Use
`--forks=N` to run the workload concurrently in forked child processes.

Add `--pick-client` to a mixed standalone/cluster `--client` list to detect the
topology at `--host`/`--port` before creating workload clients. For example:

```bash
bin/coercive --client=relay,relay-cluster --pick-client \
    --host=127.0.0.1 --port=7000 --steps=500 --seed=123456
```

This keeps every matching client in its original order, preserving `:COUNT`.
A list containing only standalone or only cluster clients is used unchanged,
without probing, so deliberate topology mismatches remain possible. The flag is
off by default and works with both `tester` and `coercive`.
The probe uses a separate PhpRedis connection with the supplied credentials and
timeouts, reads `INFO cluster`, and closes before workload hooks or forks run.
If detection fails, the invocation fails rather than guessing a topology.
It probes `--host`/`--port`, even when explicit `--seeds` are supplied; cluster
clients still use those seeds. When cycling standalone and cluster ports in the
harness, use `--port={port}` and omit `--seeds` so it defaults to that same target.

```bash
# Standalone PhpRedis, fixed seed and focused command set
vendor/bin/tester \
    --client=redis \
    --host=127.0.0.1 \
    --port=6379 \
    --steps=1000 \
    --seed=123456 \
    --commands='get*,set,h*'

# Run the same workload across PhpRedis and Relay
vendor/bin/tester \
    --client=redis,relay \
    --host=127.0.0.1 \
    --steps=500 \
    --seed=123456

# Exercise client-count-sensitive paths with eight PhpRedis connections
vendor/bin/tester \
    --client=redis:8 \
    --host=127.0.0.1 \
    --steps=5000 \
    --seed=123456

# PhpRedis cluster
vendor/bin/tester \
    --client=redis-cluster \
    --seeds=127.0.0.1:7000,127.0.0.1:7001,127.0.0.1:7002 \
    --steps=500 \
    --seed=123456
```

### YAML configuration

`bin/harness`, `bin/tester`, `bin/coercive`, `bin/sapi` (campaign, serve and client),
`bin/compatibility`, and `bin/diff` accept `--config=FILE` or `--config FILE`.
YAML parsing uses `symfony/yaml`, installed by Composer; no PHP YAML extension
is required. Existing CLI invocations continue to work.

Run `bin/lint-config campaign.yaml` to check a file before launching it, or
`bin/lint-config local-scripts/*.yaml` to check a batch. Each diagnostic names
the file. The exit status is zero when every file passes. The check reads the
runner's YAML option catalog and validates command filters offline, including
individual names, globs, categories, repeated groups, weights and safety gates.
For example, use `commands: '@cached,@invalidating'`. An unknown category such
as `@caching` prints the available categories.

Runs using `--config` apply the same lint checks automatically after merging
CLI overrides and expanding bundled child configurations. A lint error names
the file and stops startup before hooks load, Redis connections open, or
workers start.

The linter infers the runner from the sections or the explicit `runner` key.
A file containing only `workload` defaults to tester semantics. Use
`bin/lint-config --runner=diff workload.yaml` for the differential operation
catalog. Runner startup still checks other option values, installed extensions,
hook files and target availability.

A campaign file separates harness scheduling from the workload. For example,
create `campaign.yaml` with the port of your disposable Redis target:

```yaml
harness:
  jobs: 2
  runs: 10
  steps: 1000
  seed: 42
  port: [6390]
  run-timeout: 60
  output: reproducers-yaml
runner: tester
workload:
  client: redis
  port: '{port}'
  steps: '{steps}'
  commands: 'set,get,del'
  keys: 32
  output: simple
```

```bash
bin/harness --config=campaign.yaml
# Override harness values before -- and runner values after it:
bin/harness --config=campaign.yaml --jobs=4 -- --keys=100
```

`runner` selects a bundled binary: `tester`, `coercive`, `sapi`,
`compatibility`, or `diff`. With a configured runner, arguments after `--`
are **option overrides only**; do not repeat the executable name. A file with
only a `harness:` section can instead use any existing command template:

```bash
bin/harness --config=harness.yaml -- bin/tester --steps='{steps}'
```

For a standalone tester/coercive/diff invocation, use a file containing just
`workload:` and supply concrete steps/port values. An optional `runner` must
match the invoked binary. `diff` uses its own workload option catalog.
`compatibility` additionally accepts a `compatibility:` mapping for its
comparison options (`client2`, `php2`, `php-args2`, etc.).

For a SAPI campaign, set `runner: sapi` and add its server options:

```yaml
sapi:
  workers: 4
  concurrency: 2
  requests: 20
  idle-ms: 100
  step-jitter: 50
```

SAPI overrides retain their existing separation:

```bash
bin/harness --config=sapi-campaign.yaml --jobs=2 -- \
  --workers=8 -- --keys=100
# A standalone SAPI file contains sapi/workload, without harness:
bin/sapi --config=sapi.yaml --workers=8 -- --keys=100
```

For a long-lived server, `bin/sapi serve --config=server.yaml` reads a `serve`
mapping. Its `php` setting selects the server executable. In a second terminal,
`bin/sapi client --config=client.yaml` reads client controls such as `jobs`
from `client` and tester options such as `port` and `commands` from `workload`.
CLI overrides keep their usual positions on either side of `--`.

Configuration rules:

- Mapping keys are existing CLI option names without `--`. Unknown sections,
  unknown options, duplicate YAML keys, and invalid types are rejected.
- Value options take strings or finite numbers. Flags take `true` or `false`;
  `false` omits the flag. Null values are rejected.
- Lists represent repeated occurrences of a repeatable option (`hook`,
  `hook-arg`, `weight`, `commands`, `php-args`, etc.) or harness `port`.
  Use comma-separated strings for CSV value options such as `serializer`,
  `compression`, `client`, `capture`, and `include`.
- CLI scalar values override file values regardless of the position of
  `--config`. Repeated options append in order, including harness ports.
  Repeated `commands` entries intersect; `commands: ['get', 'set']` therefore
  differs from `commands: 'get,set'`. To replace a list or turn off a YAML flag,
  edit the file; existing CLI flags do not acquire a new negation syntax.
- Quote placeholders, startup ranges, `@` expressions, date-like strings,
  and values whose leading zeroes matter. `php-args` entries retain their
  existing shell-style token splitting; `sapi.php-arg` entries are single tokens.
  `tls-options` remains a JSON string, just as on the CLI.
- Relative paths, including ini files, hooks, logs, and output directories,
  are relative to the current working directory. Nothing implicitly changes
  directory. There is no environment/shell expansion, automatic config
  discovery, file inheritance, or recursive `config:` option.
- One explicit configuration file is accepted at each invocation layer.
  A CLI child such as `bin/tester --config=workload.yaml` is expanded by the
  harness before target checks, placeholder validation, or child launch.
  SAPI likewise expands workload files before writing request scripts.
  Saved arguments contain the expanded values, so editing a file does not
  change a running campaign, reduction, or reproducer.

YAML does not enable any safety categories by default. Shell setup such as
core limits and background helpers stays in the launcher. The embedded PHP API
and HTTP adapter do not load these CLI configuration files.

### Forked concurrent runs

`--forks=N` runs the workload in `N` `pcntl_fork()`ed children instead of the
current process. The parent forks and then only supervises: it never executes
commands itself, prints each child's result whole as that child finishes, waits
for every child, and exits with the most severe child status (`78` beats `1`
beats `0`). A child killed by a signal fails the run and is reported on stderr
with its signal number. `SIGINT` and `SIGTERM` are forwarded to the children; a
second one stops supervising and takes the signal's default action.

Each child runs the whole `--steps` or `--seconds` workload, so `N` children
execute `N` times the requested operations concurrently. Child seeds are drawn
from the reported `--seed`, so the children fuzz different command streams while
the run as a whole stays reproducible from `--seed` and `--forks`; each child
also reports its own seed, which reproduces that child alone when the run's
settings are given explicitly. `--script-log=repro.php` becomes `repro.1.php`,
`repro.2.php`, and so on, so concurrent children never overwrite one another's
reproduction scripts.

```bash
# Eight concurrent PhpRedis workloads against a disposable target
vendor/bin/tester \
    --client=redis \
    --forks=8 \
    --steps=10000 \
    --seed=123456
```

`Redis` and `RedisCluster` connections cannot be used after a fork, so each
child re-creates those clients from the same `--client` configuration before it
starts fuzzing. `Relay\Relay` and `Relay\Cluster` handle forking themselves, so
children keep the clients they inherited — exercising that machinery is a
deliberate part of what `--forks` tests. The option requires `ext-pcntl` and
accepts at most 1,024 children; `--forks=0` (the default) does not fork.

`--scenarios` accepts `transaction-exec`, `transaction-discard`,
`watch-unwatch-discard`, `transaction-mixed-replies`,
`transaction-cross-slot-replies`, `transaction-error-alignment`,
`transaction-queue-error`, `transaction-local-rejection`, `watch-abort`,
`watch-unwatch-commit`, `pipeline-replies`, `queued-value-mutation`,
`disconnect-recovery`, `cache-hll`, `cache-collections`,
`cluster-queue-error`, `cluster-watch-abort`, `cluster-error-alignment`, and
`lua-replies`.
Use `none` to explicitly disable them, or `random` to
select a deterministic random subset (including no scenarios) from the full
catalog. The subset is derived from the workload seed, so a reported seed
reproduces the selection. Explicit names may be combined with `random` to add
those scenarios to a random subset of the named choices.

Use `vendor/bin/tester --help` for all connection and run options. The
help path does not connect to Redis.

The fuzzer binaries (`tester`, `coercive`, and
`killer`) exit `0` when the run finished with nothing caught, `1`
when the run executed and something failed (a caught diagnostic, a differential
divergence, or a failed scenario), and `78` for a *startup failure*: the command
line was rejected, or it described an unusable configuration, so no command was
executed. Only command-line handling produces `78` — a target that cannot be
reached is a normal `1`, because the same invocation may well work against a
reachable server. Supervisors, and `harness` in particular, use
that distinction to tell "this invocation is broken" from "this run found
something".

To inspect the command catalog without connecting to Redis, run
`vendor/bin/commands`. It prints each command's type, category flags,
and available client, raw-protocol, and proxy-sampling surfaces. Its optional
`--commands` argument uses the same case-insensitive names, globs, flag filters,
and exclusions as the fuzzer:

```bash
vendor/bin/commands --commands='get*,-getex,@crossslot'
```

The catalog listing includes every safety category so filters such as
`--commands=@blocking` can be checked without enabling or executing those
commands.

### Client invocation typing

Client command calls use strict PHP typing by default. This affects only the
boundary that invokes `Redis`, `RedisCluster`, `Relay\Relay`, or
`Relay\Cluster`; workload selection, argument generation, diagnostics, and the
rest of the fuzzer remain unchanged.

Use `--invocation-mode=coercive` to exercise PHP's coercive scalar argument
handling in the client extensions:

```bash
vendor/bin/tester \
    --invocation-mode=coercive \
    --client=redis \
    --steps=1000 \
    --seed=123456
```

`vendor/bin/coercive` is a convenience entrypoint with the same
coercive default; it accepts all normal fuzzer options. Passing
`--invocation-mode=strict` overrides that default. The selected mode is stored
in `TestResult::$configuration` and emitted as both metadata and the
`declare(strict_types=...)` setting in reproduction scripts.

### Disruption fuzzing

`killer` repeatedly disrupts a running workload. `--mode` selects
what it disrupts each iteration:

- `process` (default) discovers running `tester` processes through Linux
  `/proc` and sends each one a randomly chosen signal.
- `client` connects to a Redis target and runs `CLIENT KILL` against its normal
  client connections.
- `both` does both every iteration.

```bash
# Signal fuzzer workers (the default mode)
vendor/bin/killer \
    --signals=SIGINT,SIGTERM,SIGQUIT \
    --sleep=0.8-1.2 \
    --rate=100.0

# Kill clients on a disposable Redis (or cluster) target
vendor/bin/killer \
    --mode=client \
    --host=127.0.0.1 \
    --port=6379 \
    --client-rate=25 \
    --sleep=0.5-1.0

# Do both, signalling every worker but only killing a quarter of clients
vendor/bin/killer \
    --mode=both \
    --host=127.0.0.1 --port=7000 \
    --rate=100 --client-rate=25
```

Signal names are case-insensitive and may omit the `SIG` prefix. `--sleep` is an
inclusive minimum-to-maximum range in seconds. `--rate` is the chance, from
`0.0` to `100.0`, of acting on each discovered PID or client during an
iteration; `--process-rate` and `--client-rate` override it for that action.

In `client` and `both` modes the target given by `--host`/`--port` (with an
optional `--auth=PASSWORD` or `--auth=USER:PASSWORD`) is inspected once at
startup. If it belongs to a cluster, every reachable primary and replica is
mapped and one node is chosen at random each iteration; a standalone target
always uses the single given node. Only `normal` client connections are
eligible, and the killer never targets its own inspection connection.

Every action, skipped target, failure, empty scan, and sleep is logged with
elapsed time. Process mode requires Linux `/proc` and PHP's POSIX extension;
client mode requires PHP's redis extension. The utility runs until stopped. Use
it only with disposable fuzzer workers and Redis targets; signals such as
`SIGQUIT` may produce core dumps or other diagnostic artifacts, and `CLIENT
KILL` disconnects live connections.

### Subscription callback fuzzing

`subscribe` exercises recursive subscriptions. With Relay, it also
runs the normal command catalog on the connection delivering the callback.
`--no-fork` disables PhpRedis compatibility so Relay subscription confirmations
(whose message is `null`) start the workload without a publisher process.
Every non-terminal callback runs a command batch before continuing the
subscribe/publish/unsubscribe sequence; the terminal callback unsubscribes.
In forked mode, Relay runs a batch for each received `command` action. PhpRedis
clients keep the subscription workload without executing catalog commands in
their callbacks.

```bash
# Use only a disposable target.
vendor/bin/subscribe --client=relay --no-fork \
    --host=127.0.0.1 --port=6379 --seed=42 --steps=100 \
    --commands=get,set,hget,hset --command-steps=3 --verbose \
    --script-log=/tmp/subscribe-42
```

`--steps` defaults to 100: it limits callbacks with `--no-fork` and publisher
actions otherwise. `--command-steps` is a positive number of catalog steps per
batch (default 1). `--commands` accepts the usual command, glob, exclusion, and
flag filters; omitting it selects all commands allowed by the normal safety
defaults. Blocking, local, connection, admin, flush, raw, crashing, and stateful
categories remain excluded, even when named explicitly. The no-fork workload can therefore
execute up to `(steps - 1) * command-steps` catalog steps.

The default seed is 1. Subscription actions and successive batch seeds use
separate seeded generators, so the command runner's process-global reseeding
does not disturb subscription sequencing. Repeat the seed, options, and initial
server/client state to reproduce generated commands and arguments. Forked mode
still depends on message delivery and process scheduling.

Warnings, exceptions, and Redis errors are emitted as separate fields in JSON
diagnostics, alongside the client class, batch number, and batch seed.
`--verbose` also prints successful outcomes. `--script-log=PREFIX` writes each
batch's concrete command calls to `PREFIX.000001.php`, `PREFIX.000002.php`, and
so on, refusing to overwrite existing files. These scripts replay the command
batch outside the subscription callback; use the original subscription command
and seed when investigating behavior that depends on callback context. The
ordinary command runner's capability discovery and diagnostics also run inside
the callback. A no-fork callback setup failure (such as a log file collision)
unsubscribes and returns a nonzero exit status. `pcntl` is required for forked
runs only. `Cli\SubscribeApplication` accepts an optional `clientFactory`
closure taking a `ClientConfiguration`, plus `output` and `error` streams, for
callers supplying their own client construction and output destinations.

### Temporary artifacts and retention

| Run mode | Default retention |
| --- | --- |
| Harness, including rr/ASAN/SAPI bursts | Completed uncaptured runs and discarded reduction trials are removed, including their rr traces. Captured failures are moved into reproducer directories. `--keep-work` retains temporary work; interrupted/unfinished captures preserve partial evidence. |
| Standalone SAPI burst | Successful run directories are removed; failures and interruptions are retained. `--keep-work` retains successes. |
| SAPI serve/client | Successful requests are removed as they finish; failures and partial requests remain. Server metadata, diagnostics, cores and rr recordings remain. `--keep-work` preserves full request history. |
| Tester/coercive, killer, subscribe, embedded/HTTP workloads | No automatic per-run scratch directories. Explicit script logs and caller-provided output streams belong to the caller. |
| Differential fuzzer | Successful cases stay in memory; only findings/reproducers and the signature index are persisted. |
| Coverage, command catalog/stats, reproducer viewer | No workload scratch directories; output is streamed or existing captures are read. |

Explicit `--run-log` files, shell redirections, and captured reproducers are
persistent output, not temporary work. Cleanup never scans old `/tmp` folders
or another campaign's directories.

### Long-running PHP server testing

Use `sapi serve` to keep one PHP server and its workers alive
across independent workload clients. Unlike the burst runner below, completing a
client does not restart or stop the server. Both processes can run indefinitely.

```bash
# Terminal 1: start the server; directory must not already exist.
bin/sapi serve --directory=/tmp/relay-soak \
    --workers=4 --php-ini=/path/to/php.ini --php-arg=-drelay.maxmemory=128m

# Terminal 2: use only a disposable Redis target you have selected.
bin/sapi client --directory=/tmp/relay-soak -- \
    --client=relay --port=6390 --commands=get,set,del --weight=get:3 \
    --steps=100 --keys=20 --seed=42
```

With an instrumented Linux ZTS build, add `--php=/path/to/sapi/cli/php`
and `--threads=4` to the server invocation. This sets `PHP_CLI_SERVER_THREADS`
to four **additional** serving threads per process. With `--workers=2`, the
parent and two forked workers can handle 15 requests concurrently. Use client
`--jobs=8`, for example, to run overlapping requests while some handlers are
idle. The request journal records Linux thread IDs (`tid`) on ZTS builds.

Use `--workers=0` to run one PHP process. With `--threads=4` it has five
request handlers, including the main thread. Without additional threads it
serves one request at a time. Both the soak and burst runners accept zero.

The burst runner accepts the same `--php` and `--threads` options. Its
threaded batch limit is the serving capacity, capped at 128 requests.
Both modes use the current PHP executable by default. Thread counts range from
2 to 128. With no CLI or YAML value, the server inherits
`PHP_CLI_SERVER_THREADS` if set and otherwise uses the standard process pool.
Worker healing requires forking during a request and is disabled for threaded
servers.

Use repeatable `--env NAME=VALUE` or the `serve.env` YAML list to set
environment variables for the PHP server and its launch wrappers.

Add `serve --rr` to record the PHP server and its descendants, or `--rr-chaos`
to also enable rr chaos scheduling. Use repeatable `--rr-env NAME=VALUE` to
enable recording and set variables in the recorded server's environment.
This requires `rr` on `PATH` and works with
`--daemon`, `--json` and `--server-prefix`. The recording stays at
`<server directory>/rr-trace`; `sapi info` prints that path during and after the
run. On exit, the supervisor prints the path and a replay command, or explains
why the recording is missing, incomplete, or failed inside rr. `connection.json`
and the ready event include `rr_trace`; `exit.json` and the exit event also
include `rr_problem`. Shutdown signals the tracees first and gives rr the
`--request-timeout` grace period to finalise; forced shutdown can leave an
incomplete recording, which is still retained.

For example, these settings belong in the server YAML. The client can use
the same configuration it uses for an unrecorded server.

```yaml
serve:
  php: /path/to/threaded-zts/sapi/cli/php
  workers: 0
  threads: 4
  rr: true
  rr-env:
    - USE_ZEND_ALLOC=0
    - GLIBC_TUNABLES=glibc.malloc.tcache_count=0:glibc.malloc.perturb=165
  rr-chaos: true
```

`workers` counts PHP forks. The supervisor also tracks rr and its descendant
processes, so multiple PIDs can appear in `processes.jsonl` with zero forks.

`serve` requires file-based `core_pattern` values to contain `%p`, such as
`/tmp/core.%e.%p.%t`. When a tracked process exits, it searches that pattern for
the PID and copies matching dumps into `<server directory>/cores/<pid>/`, even
if the process was reaped before its exit status could be read. Older dumps and
symlinks are excluded; existing captures and original dumps are preserved.
Relative patterns use the process's last observed working directory. Piped core
handlers are allowed with a warning, but require manual core retrieval. Capture
successes and errors are recorded in `processes.jsonl`; `exit.json` lists the
collected `cores`, and the exit report prints their paths. Core creation still
depends on OS limits and runtime settings. Copies and rr traces consume extra
disk space and are never pruned automatically.

Each collected core also gets `backtrace.<core filename>.txt` beside it. When
`gdb` is on `PATH`, the supervisor runs `thread apply all bt full` using the
server's PHP executable, saving all threads, frame locals, and gdb diagnostics.
Gdb runs in the background while worker supervision continues; shutdown waits
for pending reports. Each gdb process has a 120-second deadline measured from
launch. Missing gdb, failures, interruptions and timeouts leave diagnostics and
any partial output in the report without discarding the core. Existing reports
are never overwritten. Gdb startup scripts, auto-loading and debuginfod downloads
are disabled so report generation does not wait for prompts or network downloads.

The server defaults to `127.0.0.1` and chooses a free port. To reach it from
another machine on a trusted LAN, set `serve.host` to the IP of the server’s
LAN interface, or pass `bin/sapi serve --host=192.168.1.10`. For example:

```yaml
serve:
  host: 192.168.1.10
```

The field accepts a local IPv4 or IPv6 address or a hostname that resolves to
one. A wildcard (`0.0.0.0` or `::`) binds all interfaces for that address
family. With a wildcard, `bin/sapi info --cache` uses the machine hostname in
the browser link. Workload clients still run on the server machine. The server
uses plain HTTP, so keep the listener on a trusted network.

The TUI identifies the server with a compact
12-character tag such as `a1b2c3d4e5f6`. The full ID
`rct-sapi-1000-a1b2c3d4e5f6` remains accepted; plain/daemon output also prints the
directory, supervisor PID and client command.
Once ready, it writes the directory path to `/tmp/<id>` and atomically updates
`/tmp/rct-sapi-<uid>-latest`. These per-user files contain paths, not credentials.
If PHP uses a different temp directory, the pointers are written there instead;
server and client must use the same temp directory and user.

Omit the selector to connect to the latest successfully started server, or pin
one explicitly by ID. `--directory` still works and cannot be combined with
`--server`:

```bash
bin/sapi client -- --client=relay --port=6390 --seed=42
bin/sapi client --server=rct-sapi-1000-a1b2c3d4e5f6 -- \
    --client=relay --port=6390 --seed=42
```

With no workload options, even `sapi client` works (using
the ordinary fuzzer defaults). Pointers remain after shutdown: stopped, missing
or unresponsive servers fail instead of falling back to some other server.
With multiple servers, latest means the last one to finish startup, not the
last one still running. An explicit ID remains tied to its original directory.

The client must run on the same machine with access to the private server
directory. No Redis connection is made when starting the server. Run additional
clients against that directory with independent workload options and seeds.
Each client sends one request at a time by default; `--jobs` enables concurrent
requests within a single client. All four client types
(`redis`, `redis-cluster`, `relay`, `relay-cluster`) use the ordinary workload
engine: command and flag filters, weights, safety gates, serializers, compressors,
TLS, hooks, differential/scenario settings, and invocation modes remain available.
Persistent connections are enabled automatically. `--forks`, `--script-log`, and
workload `--help` are reserved; use `tester --help` for workload help.

For mixed targets, SAPI clients accept a comma-separated workload port list:
`bin/sapi client -- --client=relay,relay-cluster --pick-client --port=6379,8000`.
Requests cycle through the ports in order, recording the concrete port in each
request script. `--pick-client` probes that target and keeps the matching client
topology. A single `--port` pins one target; cluster seeds default to that port
unless explicitly supplied with `--seeds`.

Use `info` for extended details and `list` for all running servers discovered for
the current user in the same temp directory:

```bash
bin/sapi info                 # Latest server, including stopped ones
bin/sapi info a1b2c3d4e5f6    # Tag from the TUI
bin/sapi list
```

`info` also accepts `--server=ID` or `--directory=PATH`. Both inspection commands
show the tag, full directory, HTTP address, supervisor PID, start time, worker
count, PHP executable/startup arguments, startup seed, log locations and full
client command. Running servers include a stop command. Authentication tokens
are not printed. `list` skips stopped servers and missing/malformed metadata;
it reports when none are running. Inspection checks the supervisor's open
request journal in `/proc`, so stale/reused PIDs are excluded and busy workers
do not make a running server disappear. No HTTP requests or Redis commands are
sent, and no workload artifacts are created by inspection.

#### Monitor SAPI runs and Relay's shared cache in a browser

Run `bin/sapi info --cache` and open the private URL it prints. To select a
particular server, use `bin/sapi info a1b2c3d4e5f6 --cache` with its TUI tag.
Start a fresh server after upgrading. The link grants inspection access for
that run. Its fragment stays in the browser and is sent to the data endpoints
in a separate request header. Keep the link private.

- **Overview** opens by default and refreshes every two seconds. It shows
  server uptime, request totals and throughput, worker health, OS thread
  counts per process and the configured extra threads. The server table
  lists running requests and the most recent completions with PID, thread
  ID, duration, exit code and HTTP status.
  Each active client and the last client to stop show their own seed,
  job target and configured range, progress, failures, timeouts and last
  ten completions. A client can time out while the server is still working.
  The monitors publish independent snapshots about once a second in the
  private run directory, including with `--no-tui` or `--daemon`. Compare
  sample times when counts differ. The page marks running processes stale
  after five seconds without an update. This view works without Relay.
- **Statistics** shows hits, misses, evictions and memory usage, including the
  change since the previous sample. **Endpoints** shows each endpoint's cached
  key counts by database, writers, flushes and tracking stats as reported by
  the installed Relay build. Both views refresh every five seconds by default.
- **Key leases** → **Request key snapshot** samples one Relay client at the
  end of a subsequently scheduled workload request. Standalone samples cover
  the client's selected database. Cluster samples identify keys by primary.
  Compare each key's stored generation with its global lease generation to
  see which entries are stale. The capture time, worker PID, current/stale
  totals and up to 500 entries are retained in `relay-keys.json` in the run
  directory. With idle or PhpRedis-only workloads, collection stays pending.
- **Writer leases** shows active lease owners and generations. **Heap
  allocations** shows allocated/free bytes and up to 500 physical blocks
  and freelist entries each. Relay builds with allocation-site metadata also
  show the largest sites by total bytes in use across the whole heap. Both
  views require a Relay debug build. Relay materializes the full heap or key
  dump before the viewer limits the displayed rows. Large dumps can occupy a
  worker and count against its PHP memory limit.

The inspector runs in the serving PHP pool. Opening it counts as a PHP
request in Relay usage stats. Key snapshots use an existing workload client.
With the default loopback binding, forward the port over SSH for remote access.
With `serve.host` set to the LAN address, open the link directly.

On a terminal the server uses the same php-tui grid, bordered panels and table
widgets as the harness. The compact header shows the server tag and aligns uptime, request totals,
completed and in-flight counts, average requests/second, live forked workers
versus configured workers, and whether the serving parent is up. With process
wrappers, the worker count includes other tracked descendants. The
request table shows running requests first, followed by the newest completed
requests, with coloured status, worker PID, elapsed time, exit code, HTTP status
and request path. php-tui sizes and clips the widgets to the terminal.
`--history=N` bounds completed server rows in the TUI and browser
(default 10, range 1..1000). It is independent of how many rows fit on
screen. `--no-tui`, or redirected stdout, emits
request events and periodic totals instead. To detach the supervisor and write
its output to `supervisor.log`, add `--daemon` to `serve`. Startup waits for a
successful readiness check before printing the client command. The daemon uses
the same PHP executable as the launcher; `--php-ini` and repeatable `--php-arg`
configure the **server**. Repeatable `--server-prefix` supports wrappers such as
Valgrind. Server `--seed` (default 0) controls startup-template substitutions.

Client options before `--` are `--directory`, `--server`, `--requests=N` (0 means
unlimited, the default), `--jobs=N` or `--jobs=MIN-MAX` (bounds 1..128),
`--idle-ms=N` (100, range 0..60000), `--request-timeout=N` (30
seconds), `--no-tui`, and `--keep-work` (retain successful request artifacts). The workload `--steps` and `--seconds` budgets apply to **each request**.

On a terminal, `sapi client` shows a dashboard in the same style as the server:
uptime, seed, request totals, completions, failures, in-flight requests, average
requests/second and the current/configured job count. Its request table shows
running requests followed by the ten newest completions, with status, request
number, seed, elapsed time, exit code and script filename. Ctrl+C stops the
client and restores the terminal; the exit code and artifact location print
afterwards. Full responses are captured in the usual request artifacts, subject
to the existing retention rules. Use `bin/sapi client --no-tui -- [workload options]`
for the previous full-response and request-event output. Redirecting stdout also
selects that output automatically.

Without `--jobs`, the client sends one request at a time with an `--idle-ms`
pause after each. `--jobs=4` keeps four HTTP requests in flight, replacing each
as it finishes without waiting for slower requests. `--jobs=1-4` starts at one
and repeats the target sequence `1, 2, 3, 4, 3, 2, 1, ...`, advancing after each
completion. Decreases let existing requests finish; increases fill immediately.
This deterministic ramp exercises changing numbers of idle server workers.
Explicit `--jobs` bypasses `--idle-ms`, including `--jobs=1`. `--requests` limits
the **total** dispatched requests; startup and the final drain can have fewer
requests than the lower bound. Jobs count HTTP connections, not server workers;
requests beyond the available serving pool queue at the server. Multiplexing
uses PHP sockets with bounded-memory response captures, without extra processes
or dependencies. In plain output mode, each response prints whole, followed by
its request number and path. The jobs setting is recorded in the client's `workload.json`.

The first request uses the workload seed (0..2147483647); subsequent seeds come
from a private deterministic generator, unchanged by `--jobs`. Omitting it selects and records a seed.
Every request gets a fresh PHP script with fixed arguments, executed through the
same application as the burst runner.

If a request finishes cleanly with exit 0 or 1 but logs no workload calls,
the client counts it as a failure, keeps its artifacts and continues. For
example, the `--pick-client` probe can hit a Redis read timeout before the
workload starts. Look in `server.stderr.log` for the underlying error.
The client stops with exit 1 after **three consecutive empty requests on
the same port**, even with `--continue-on-failure`. A logged invocation
resets that port's count in completion order. The replay preamble alone
doesn't count. The dashboard marks these requests `EMPTY` and shows the
original workload exit code. The client summary and `exit.json` report
`failures` and the subset `empty_requests`.

Once a workload has logged a call, the first exit 1 stops the client by
default. Add `--continue-on-failure` before `--` to keep sending after
confirmed workload failures, including failed scenario assertions. A finite
run exits 1 if any request failed, including an empty request. Startup errors,
incomplete replies and unconfirmed PHP shutdowns always stop the client.
Restart `sapi serve` if its router predates shutdown markers for exit 1.

When a workload HTTP request times out, the client records the timeout, retains the
script and partial response, and keeps sending requests. A finite run with only
successes and timeouts exits 0. To exit 124 on the first timeout, pass
`--stop-on-timeout` before `--` or set `stop-on-timeout: true` under `client`
in YAML. The initial readiness check still requires a timely response.
Clients can be restarted or replaced without recycling the server workers.
Workload seeds are reproducible. Worker scheduling, shared Redis state and
concurrent interleaving can vary.

The TUI places a worker pane between the summary and requests. It lists each
worker and the serving parent by PID, with Running, Exited or Missing state,
exit code and terminating signal number. A dash means unavailable or not
applicable; missing/reaped processes are not assumed to have exited successfully.
Exited or missing workers stay visible for five seconds after detection, then
leave the pane to make room for live workers, whether healing is enabled or not.
Their PIDs, exit codes and signals remain in `processes.jsonl`, `exit.json` and
the final printed report; `bin/sapi info` shows the paths to those records.

Ctrl+C or SIGTERM stops the server supervisor and all its workers. For a daemon,
use the printed `kill -TERM PID` command. The supervisor sends SIGINT to the PHP
pool for normal process teardown (including GCC coverage output), allowing up to
`--request-timeout` seconds before SIGKILL. Crashes or forced termination can lose
unwritten coverage counters. By default, worker exits are recorded
without stopping the supervisor or surviving processes. Even with no forked
workers left, the PHP parent can keep serving. Parent exit always stops the
supervisor and cleans up the remaining workers. To stop on the first worker
exit (including code 0), pass `--stop-on-worker-exit`, for example:
`bin/sapi serve --stop-on-worker-exit`.

Pass `bin/sapi serve --heal` to replace exited workers by sending authenticated
fork-only requests to the surviving server processes, including the serving
parent. The server PHP must provide `pcntl_fork()`. Healing restores `--workers`
without restarting the server or replaying failed workloads. Fork requests are
serialized and capped at the configured pool size, including delayed requests
after a timeout. Failed attempts are retried with a one-second pause; a busy
pool can delay recovery. With wrappers, the cap uses the same descendant count
as the worker display. Replacement processes remain in the server process group
and are included in shutdown cleanup. `--heal` is off by default and cannot be
combined with `--stop-on-worker-exit`. Parent exit still stops the supervisor;
healing cannot recover a dead parent or a pool with no responsive process.
Original worker exits and core diagnostics remain recorded. Healing attempts
are logged in `processes.jsonl`, with replies retained as `heal-N.http`.

Stopping or timing out a client closes its HTTP connection but does not cancel PHP already running on the
server. Stop the server to terminate a stuck request. Server `--request-timeout`
bounds readiness, each healing request and shutdown, not the lifetime of the
server. Exit codes follow the burst runner: 78 for configuration errors, 124 for client request timeouts,
128+signal for interruption or a process death that stops the supervisor, and 1
for other failures. Worker exits that do not stop the supervisor remain recorded
individually in the process history and final report.

The fresh directory is private (0700). `connection.json` stores the local address,
authentication token and startup settings; do not publish it. Workload requests
authenticate with the run token and can execute each generated script once. The browser inspector serves fixed routes under
`/relay-cache/` with a separate credential for cache data. Do not expose the server or
its directory publicly. The same Linux `/proc`, `setsid`, `pcntl` and `posix`
requirements as the burst runner apply; no new dependency is required.

After restoring the terminal, the supervisor prints its exit code, the initiating
reason, live worker counts before cleanup, observed per-PID exit details, and
report paths. On failure it also prints the last 8 KiB of server stderr. It ends
with a guide to the exit report, process history, full PHP stdout/stderr logs,
and request history, including their full paths. This
makes normal exits, signals, and missing/reaped processes distinguishable even
when the TUI itself disappears. A signal number does not establish its cause
(for example, SIGKILL alone does not prove an OOM kill).

`processes.jsonl` records observed PID starts/exits, raw wait status, exit code,
signal and core-dump flag when available. Each observation identifies whether it
occurred during normal operation or supervisor cleanup; requested SIGINT/SIGKILL
cleanup signals are separate events. Unknown statuses are `null`, never guessed
to be successful exits or crashes. Because workers are grandchildren, a status
already reaped before polling can be unavailable. `exit.json` retains the reason,
before/after pool snapshots and stderr tail; full server logs remain intact.

For machine-readable monitoring:

```bash
bin/sapi serve --json > sapi-events.jsonl
```

`--json` disables the TUI and emits JSON Lines with `type` values `ready`,
`request`, `status`, and `exit`. Status events include live pool counts and
per-process state; the final exit event includes the same report as `exit.json`.
Server stderr stays in its own artifact log; CLI errors and the final diagnostic
file guide go to stderr, keeping stdout valid JSON Lines. With
`--daemon --json`, the launcher prints a `daemon` event and the detached
supervisor writes its JSON events to `supervisor.log`, keeping supervisor errors
separate in `supervisor.stderr.log`.

Artifacts include `server-command.txt`, server stdout/stderr logs,
`supervisor.pid`, `server.ready`, `requests.jsonl` (recent start/finish events),
`request-failures.jsonl` (failed completion events, when any), and final `exit.json`.
Each client initially gets `clients/client-*/workload.json`, request scripts,
executable `.calls.php` concrete call logs, raw `.php.http` responses and
`.executed` markers preventing replay. **After each successful HTTP request,
the client removes that request's files before refilling its slot.**
Cleanup also requires the router's completion marker after its PHP shutdown
callbacks; success headers alone do not authorize deletion. Restart existing
`serve` processes after updating so their routers supply this marker.
Clients remove empty request buckets and remove their own directory when every
request succeeded. Failed, timed-out and interrupted requests retain their scripts,
call logs, partial responses and client metadata.

Use `sapi client --keep-work` to retain successful requests too, or set
`serve --keep-work` to apply it to all clients. This matters for delayed crashes
and idle-worker defects that need earlier successful calls for reproduction.
The driver scripts are small, but `.calls.php` files embed concrete arguments
and can be megabytes each; HTTP responses can also be large. Default cleanup
bounds their accumulation to active or unsuccessful requests, rather than the
server's entire request history.

The supervisor compacts `requests.jsonl` after consuming at least 1 MiB and
reaching its end. Writers and compaction share a lock, so unread and partial
records are preserved. Counters and TUI history survive compaction; failed
completion events are saved separately before compaction. `serve --keep-work`
disables it. The server directory remains available to `info` after shutdown.

Server diagnostic logs, daemon output, redirected client/JSON output, rr
recordings, core dumps and retained failures can still grow. Continuous rr
recordings cannot be pruned while preserving replay: use a fresh **disk-backed**
`--directory`, or finite harness-managed bursts for long recording campaigns.
User-selected log files are never truncated automatically. Existing run
folders and crash evidence are not swept by cleanup. A partial response without
a finish event can indicate a worker died during a request; consult
`server.stderr.log` and the retained concrete call log.

### PHP server workers and idle invalidations

`sapi` runs workloads in real HTTP requests against a private
`PHP_CLI_SERVER_WORKERS=N php -S` server. Workers stay alive between requests,
allowing Relay's RSHUTDOWN idle invalidation handler to run while other workers
mutate the same Redis keys. This runner requires Linux, `/proc`, `/usr/bin/setsid`,
`ext-pcntl`, and `ext-posix`; no HTTP client extension is required.

```bash
# Use only a disposable Redis target you have selected.
bin/sapi --workers=4 --concurrency=2 --requests=30 \
    --idle-ms=100 --php-arg=-drelay.maxmemory=128m -- \
    --client=relay --port=6390 --commands=get,set,del --weight=get:3 \
    --steps=100 --keys=20 --seed=42
```

Options before `--` control the server. Options after it are the usual fuzzer
options, including filters, weights, serializers, compressors, hooks, cluster
settings, safety gates, and invocation mode. `--steps` is the budget **per
request**. The first request uses the supplied seed; later seeds come from a
private seeded generator. Each request has a deterministic filename and fixed
options; commands and their concrete arguments are generated inside the request
using the existing workload engine and recorded in a separate `.calls.php` file.
There is no preliminary CLI execution against Redis.

Use `--step-jitter=PERCENT` before `--` to stagger completion within each batch.
It accepts an integer from 0 to 100 and defaults to 0 (unchanged budgets).
For example, `--step-jitter=90 -- --steps=1000` assigns each request between
100 and 1,000 steps. Each request's seed independently selects a whole-percent
scale between `100 - PERCENT` and 100; the scaled budget is rounded up, with a
minimum of one step. The request-seed sequence does not change when jitter is
enabled. Scripts contain their concrete budgets, and `workload.json` records
`step_jitter` and the ordered `request_steps` list alongside `request_seeds`.

The dispatcher waits for the whole batch, so workers finishing shorter requests
can stay idle while longer requests continue writing. Harness step reduction
keeps each request's scale fixed and reduces its budget with `{steps}`. Nonzero
jitter requires positive `--steps` (default 100); time-only `--steps=0` runs
remain available with jitter disabled. A `--seconds` limit can still end a
request before its step budget is exhausted. Budgets are deterministic, while
execution times and worker assignment remain dependent on scheduling.

Persistent connections are enabled for all four supported clients. The ordinary
CLI exposes the same behavior as opt-in `--persistent`, and library callers can
use `ClientConfiguration(persistent: true)` (default `false`). Standalone clients
use `pconnect()` and cluster clients receive the persistent constructor flag.
Connection logs and standalone Relay reconnects preserve this choice.

Defaults are four forked workers, two concurrent requests per batch, twenty
requests, and 100 ms idle time between batches and after the final batch. PHP's
server parent can also handle requests, so the serving pool can contain N+1
processes. Keep concurrency below the pool size to leave workers idle while
others execute commands. Worker assignment and interleaving are not deterministic;
this exercises idle invalidations but does not guarantee every worker is warmed
or provide an idle-cache correctness oracle by itself. Seeded choices can still
depend on Redis state; concrete call logs retain what actually ran.

The server binds only `127.0.0.1` on an automatically selected free port. A
run-specific request header and a router allow only readiness and the generated
request paths, ignoring request-controlled configuration. A readiness check
verifies server identity before dispatching workloads; a port allocation race
fails the run. Do not expose this server or the generated directory publicly.
`--forks` and `--script-log` are unavailable here because the runner owns process
concurrency and per-request call logs. The existing `Http\TesterEndpoint` remains
an independent embedding API.

`--request-timeout` (default 30 seconds) bounds readiness, each batch, and normal
server shutdown. The runner monitors worker deaths during requests and idle
periods, retains partial HTTP responses, and stops the server process group on
completion, failure, or interruption. Timeouts exit 124, observed signal deaths
exit 128+signal, invalid workloads exit 78, and PHP fatals or incomplete HTTP
responses fail the run. A worker's sanitizer or nonzero Valgrind error summary
also fails the run even if the server parent exits successfully.

Standalone bursts use a fresh private temporary directory printed on stderr;
`--directory=PATH` selects another fresh directory and refuses to reuse an
existing one. Successful bursts remove that directory unless `--keep-work` is
set. Failures and interrupted bursts retain it. Harness-owned bursts leave
retention to the harness, including its `--keep-work` setting. It contains `workload.json`, request scripts, concrete
call logs, raw `.http` responses (including worker PID headers), server stdout
and stderr, the exact server command, and recorded process IDs. Interrupted
requests may have partial call logs or responses. Startup options for the server
must be supplied with repeated `--php-arg=TOKEN` and/or `--php-ini=FILE` when
running standalone; arbitrary `php -d` options on the supervisor are not copied
automatically.

The existing harness can supervise whole server lifetimes:

```bash
bin/harness --jobs=2 --runs=10 --steps=100 \
    --php-args=-drelay.maxmemory=128m --port=6390 --run-timeout=120 \
    --capture=crashes,sanitizers,memory,timeouts,failures -- \
    bin/sapi --workers=4 --requests=20 -- \
        --client=relay --port={port} --commands=get,set,del \
        --steps={steps} --seed={seed}
```

Each harness job owns one server and an isolated `sapi/` artifact directory.
The harness forwards its chosen PHP binary, concrete startup arguments and ini,
including seeded startup substitutions. Captures and minimized captures retain
`sapi/`, collect cores for server descendants using the configured core pattern,
and preserve the startup arguments in `command.txt`. Run that command to create
a fresh server run; do not execute captured scripts in place because their call
logs would be overwritten. The harness also cleans up the server group if its
supervisor dies. `--directory` is reserved for standalone use. Successful runs
follow the harness's usual `--keep-work` policy.

Add `--rr` to the harness to record the supervisor and server process tree, or
use `--asan` in a separate campaign. For Valgrind, pass wrapper tokens before the
SAPI separator, for example `--server-prefix=valgrind
--server-prefix=--trace-children=yes --server-prefix=--error-exitcode=99`, and
include `failures` in the harness capture list. Set `USE_ZEND_ALLOC=0` when
appropriate for your Valgrind build. Valgrind output defaults to the preserved
server stderr log. Tools and extensions must be installed for the selected PHP;
these switches do not build or install them. Step reduction replays the entire
request schedule with fewer steps per request; timing-sensitive failures may
not reproduce, so retain the original capture and rr trace.

### Parallel fuzzing harness

`harness` runs many fuzzer workers in parallel behind an
AFL-style dashboard, and turns a crash, timeout, memory leak, or non-zero exit
into a saved reproducer directory. It never interprets the workload itself — it
launches the command you give it after `--`, substituting a few placeholders per
run.

```bash
vendor/bin/harness \
    --jobs 4 \
    --reduce steps \
    --rr --rr-chaos \
    --capture crashes,leaks,timeouts \
    --run-timeout 120 \
    --php "$(farmroot)/sapi/cli/php" \
    --php-ini "$(farmroot)/php.ini" --php-args -drelay.maxmemory=1g \
    --port 7000 7001 7002 7003 --isolate-ports \
    -- \
    vendor/bin/coercive \
        --client=relay-cluster --seconds 2 --steps {steps} \
        --host=127.0.0.1 --port={port}
```

Placeholders in the template are replaced for every run: `{port}` (a port drawn
from `--port` or assigned by evilresp), `{steps}` (the current step budget),
`{seed}` (the run's seed, also appended as `--seed=N` when the template does not set it), `{job}` (the job
slot, `0 .. jobs-1`), and `{run}` (the global run counter).

Use `--evilresp-upstream HOST:PORT` to start a fresh foreground cluster proxy
for each worker. Set the worker host to `127.0.0.1` (the default) and use
`{port}` wherever the worker needs the proxy seed.

```bash
bin/harness --jobs=2 --runs=4 --seed=4100 --evilresp-upstream=127.0.0.1:8000 -- \
    bin/tester --client=redis-cluster --port={port} --commands=get,exists --steps=64
```

The equivalent YAML option is `harness.evilresp-upstream`. It replaces the
static port pool. Each job has its own listeners and topology timeline, while
all jobs share the disposable upstream cluster and its data. The harness runs
`evilresp --proxy HOST:PORT --auto-port --ready-json`, waits up to 30 seconds
for a version 1 cluster readiness record, then passes its seed port to the
worker. A standalone discovery result stops the campaign. Use
`--evilresp-binary PATH` to select a build outside PATH. Each proxy defaults
to one Tokio worker thread unless `TOKIO_WORKER_THREADS` is already set.

The harness stops the proxy when the worker finishes or the campaign is
interrupted. Reduction trials also get fresh proxies. Captures and retained
work directories include `evilresp-ready.json` (all listener mappings) and
`evilresp.log`. To reuse a captured worker command, start a fresh proxy against
the same upstream with `--listen 127.0.0.1:<captured-port>` first. Its listener
range must be free.

`--php` picks the interpreter; `--php-args` adds startup arguments in front of
the fuzzer script, so `--php /usr/bin/php --php-args -drelay.maxmemory=1g` runs
every worker as `/usr/bin/php -drelay.maxmemory=1g ...`. It may be repeated, and
a value that holds several arguments is split the way a shell would
(`--php-args="-d a=1 -d b=2"`); nothing is passed through a shell, so quoting is
only interpreted there.

The default worker interpreter is `PHP_BINARY` from the harness process. When
launching the harness with `farmrun`, workers therefore use that farm build too.
For a separately built coverage extension, set `--php` to the interpreter it
was built against (for example, `--php /usr/bin/php8.5`). With `--php-args '-n'`,
the supplied INI must configure any shared extensions and their `extension_dir`;
these are not inherited from the harness's INI. Extensions compiled into PHP
remain loaded with `-n`, so it cannot replace a built-in Relay with a coverage
shared library.

Startup arguments support random substitutions, selected independently for each
expression once per run:

- `{a,b,c}` picks one explicit value. Choices are trimmed and cannot be empty
  or contain commas, braces, or newlines.
- `{0-100}` picks an integer, including either endpoint. Signed bounds work,
  including `{-100--1}`. Bounds must fit in a PHP integer.
- `{0.0-100.0}` picks a floating-point value, including either endpoint. A
  decimal point in either bound selects floating-point generation; mixed bounds
  such as `{0-1.0}` also work. Bounds must be finite and ordered low to high.
- `{8m-128m}` converts the bounds to bytes using PHP's INI quantity parser,
  then picks an integer byte count from **8388608 through 134217728**, inclusive.
  Suffixes `K`, `M`, and `G` are case-insensitive and multiply by 1024,
  1024², and 1024³, just as for `memory_limit`. Units may differ between bounds
  (`{512k-2m}`); a bound without a suffix is bytes (`{1024-8m}`). Fractional
  sizes, unsupported suffixes such as `MB` or `T`, and overflowing quantities
  are rejected rather than using PHP's warning-based fallback values. Lists
  such as `{8m,128m}` continue to select literal strings.

You can embed several expressions in a value, such as `{64-256}M`. Quote the
option value to prevent your shell from expanding braces first:

```bash
bin/harness --seed 123 \
    --php-args='-d relay.maxmemory={8m-128m} -d precision={10-17}' \
    --php-ini fuzz.ini -- bin/tester --steps '{steps}'
```

Expansion happens after argument splitting, so a chosen value is never parsed
as shell code or split into additional arguments. For choices containing spaces,
also quote that argument inside the option, e.g.
`--php-args='-d "include_path={path one,path two}"'`. Ordinary braces such as
`{name}` and PHP INI environment references such as `${HOME}` are left alone.
Reversed ranges, out-of-range bounds, and empty list choices are startup errors.

`--php-ini FILE` selects the INI file passed to PHP with `-c`; it must exist and
be readable. The same expressions work **inside the file**, for example:

```ini
relay.maxmemory = {8m-128m}
precision = {10-17}
relay.cluster.timeout = {0.1-0.9}
```

If the file contains substitutions, the harness snapshots its text at startup,
then writes a concrete `php.ini` in each run's work directory and passes that
path to PHP. The source file is never modified. Files without substitutions
continue to be passed directly. The run seed determines the choices without
consuming the fuzzer's random sequence; reduction retries reproduce the same
choices from the snapshot. Editing an injected INI template takes effect on the
next campaign. The version banner and debug-build check use a separate concrete
rendering with the base seed (or zero when no seed is given).

Every captured failure keeps the INI actually used as `php.ini`, including a
generated file. `meta.json` records the concrete startup arguments and original
launch command; `command.txt` uses the captured INI's absolute path so it remains
usable after the work directory is removed. Minimized captures also keep their
generated INI. `--php-args "-c FILE"` alone does not process or preserve INI
contents; use `--php-ini` for that.

Port handling is deliberately two-mode. Give one or more `--port` values;
`--port-select` is `cycle` (round-robin, default) or `random`. Without
`--isolate-ports` several concurrent runs may share a server, which exercises
the shared-target edge cases; with `--isolate-ports` a port is only ever handed
to one running job at a time, so runs are isolated in Redis and effective
concurrency is capped at the number of ports.

`--capture` is a comma list of what to save as a reproducer; the default is
`crashes` (`crashes,sanitizers` under `--asan`). The kinds are:

- `crashes` — the run dies from a crashing signal
  (`SIGSEGV`/`SIGABRT`/`SIGBUS`/`SIGILL`/`SIGFPE`/`SIGSYS`/`SIGTRAP`, or a
  `128 + signal` exit).
- `sanitizers` — stderr holds an AddressSanitizer, LeakSanitizer, or
  UndefinedBehaviorSanitizer report (`ERROR: AddressSanitizer:`, a `SUMMARY:`
  line, `AddressSanitizer:DEADLYSIGNAL`, or a UBSan `file:line: runtime error:`).
  A report outranks every other kind except a timeout, since ASAN turns a
  `SIGSEGV` into a report and `exit 1`. `meta.json` records `sanitizer_message`
  (the first matching line) and `asan_environment`; the full report stays in
  `stderr.log`. Reduction requires another sanitizer report.
- `leaks` — a leak report was printed to stderr, from either allocator: a
  **debug** PHP build's Zend memory manager
  (`=== Total N memory leaks detected ===`), or Relay's own shared allocator
  built with `RELAY_SH_TRACK_LEAKS`
  (`relay.c:5636 leaked block of 112 bytes at 0x… allocated by pid …`). Leaks do
  not change the exit code, so the harness only scans for them when `leaks` is
  requested, and warns at startup if `--php` is not a debug build. The
  reproducer's `meta.json` records `leak_count`, `leak_bytes`, `leak_site`, and
  `leak_source` (`zend-mm` or `relay-shm`).
- `memory` — PHP reported `Allowed memory size ... exhausted`, `Out of memory`,
  or `Possible integer overflow in memory allocation`. Both stdout and stderr
  are scanned, including debug-build diagnostics. The reproducer's `meta.json`
  records `kind: "memory"`, `memory: true`, and `memory_message`; the full logs
  retain the stack trace. Reduction requires another memory failure, so an
  unrelated exit with the same code does not count. Crashes and timeouts take
  precedence over memory errors, which take precedence over leak reports.
  Use `--capture crashes,memory` to capture these alongside crashes. A SIGKILL
  alone is not classified as memory exhaustion without an allocation diagnostic.
- `timeouts` — the run exceeded `--run-timeout`, or a supervised SAPI deadline
  expired (exit 124). Harness termination escalates: `SIGTERM` first for a clean exit,
  then `SIGKILL` after a short grace period if it is still alive. The
  reproducer's `meta.json` records `run_timeout_seconds` and `kill_signal`
  (`SIGTERM` or `SIGKILL`, so a genuinely wedged process is visible) when the
  harness deadline expires. Both fields are null for a child-reported timeout,
  which can occur even without `--run-timeout`.
- `failures` — any other non-zero exit (the fuzzer's own "caught a diagnostic"
  exit).

Reproducers are written to `./reproducers` by default; use `--output DIR` to
choose another directory.

`--capture crashes,leaks,memory,timeouts,failures` captures everything. Each capture
becomes `<output>/<kind>/<harness-pid>.<nnnnn>/` — for example
`reproducers/crash/48213.00001/` — grouped by the classified failure kind:
`crash`, `sanitizer`, `memory`, `leak`, `timeout`, or `failure`. Existing captures are left
in place. Each capture directory holds
`command.txt`, `meta.json`, `stdout.log`, `stderr.log`, any matching core dump
and its `backtrace.<core filename>.txt` report,
the `php.ini` copy when `--php-ini` was used,
and — under `--rr` — the finalised `rr-trace/` (the harness waits for rr's
`incomplete` sentinel to clear, up to `--trace-timeout`). The seed, run number,
signal, exit code, and capture time all live in `meta.json`. Each campaign works
in its own `<output>/.work/<harness-pid>/` and removes only that subtree when it
exits, so a harness sharing an output directory with another one never deletes
or reuses a live run's directory. Work directories and rr traces for runs that
are not captured are deleted; `--keep-work` keeps them.

`--run-log FILE` appends every finished run's stdout to one file. Only a
captured run keeps its output otherwise — the rest is deleted with the work
directory — so this is the way to watch or mine what the fuzzers actually
reported across a whole campaign rather than only where it broke. Each run
contributes one block: a `#` header line naming it, followed by that run's
output verbatim.

```
# 2026-09-05T18:22:41+00:00 harness=48213 run=17 seed=920144 port=7001 steps=5000 pid=48260 4.02s :: ok
{
    "seed": 920144,
    ...
}
```

The label after `::` is the same one the dashboard shows — `ok`, `SIGSEGV`,
`timeout (SIGKILL)`, `memory`, `leak 2 (2048 bytes, zend-mm)`, or `exit 1` — so
`grep '^#' runs.log | grep -v ':: ok'` lists
every run that did not pass, and `grep -v '^#' runs.log | jq …` reads the run
documents as the stream of JSON that `--output=json` produces. Blocks are
written whole by the harness after each child is reaped, so concurrent runs
never interleave; the trade-off is that a run appears in the log when it
finishes, not while it runs. A run that printed nothing (killed before it
flushed, for instance) still gets a header, followed by `# (no output)`.
Shutdown skips further run-log collection; interrupted runs keep their individual
logs under `<output>/.work/<harness-pid>/`.

The file is appended to and never truncated — several campaigns may share one,
which is why each header carries the harness pid — and the resolved path is
recorded in `<output>/<harness-pid>.run-info.txt` as `run log:`. Reduction
re-runs are not logged: they replay one seed many times and would bury the
campaign. Only stdout is captured; stderr (`--verbose` command logging, leak
reports, rr's diagnostics) stays in the reproducer directories and under
`--keep-work`. A path that cannot be opened for appending is a startup error,
before any run is spawned.

A run whose stderr holds rr's own death is **not** a finding and is not
captured at all. When rr itself dies — a terminal resize stopping the tracee
inside `Task::spawn()`, or another process pulling the trace directory out from
under it — the harness' child *is* rr, so the recorder's `SIGABRT` arrives
looking exactly like a crash in the client. An `[FATAL src/…]` line or a
`=== Start rr backtrace:` dump in a run's stderr therefore discards it whatever
state the trace was left in, since rr can also die after finalising a perfectly
good recording. Those runs are counted as *rr aborts*, appended one line each to
`<output>/rr-aborts.log` (time, harness pid, run, seed, and rr's diagnostic),
and reported in the closing summary; the harness warns once when they account
for half or more of a campaign, which usually means the machine is unhealthy or
a second harness is writing to the same output directory. Use `--keep-work` to
keep the artifacts of one for inspection.

A capture whose rr trace never finalised, with nothing from rr to say the
recorder was at fault, is still a failure — just one that cannot be replayed,
since `rr replay` cannot open a trace that still holds its `incomplete`
sentinel. Those runs are parked under `<output>/failed/<harness-pid>.<nnnnn>/`
with the same artifacts plus a `FAILED.txt` saying why, `capture_failure` and
`rr_trace` fields in `meta.json`, and they are counted separately as *failed
reproducers*: they do not count toward `--reproducers N`, are never fed to the
reducer, and do not make the harness exit non-zero. Everything directly under
`<output>/` stays re-runnable. A minimised re-run whose trace does not finalise
records `trace_failure` in `<repro>/minimized/meta.json` and files no trace.

To keep those recordings from failing in the first place, each run is launched
through `setsid(1)` when one is available, so it runs in its own session instead
of the harness' process group. The terminal's signals — `SIGINT` on Ctrl+C,
which would bypass the harness' shutdown handling, and the
`SIGWINCH` of a window resize, which is what aborts rr — then never reach the
children. The harness verifies at startup that `setsid` execs in place rather
than forking (a forking one would hide every run's exit status) and falls back
to launching children directly if it does not, warning when `--rr` is on. The
binary used, if any, is recorded in `<output>/<harness-pid>.run-info.txt` as
`detach:`. One consequence: runs no longer die with the terminal, so a harness
killed outright can leave a run to finish on its own.

Naming captures after the harness pid lets several harnesses share one output
directory: each campaign's reproducers stay grouped within each failure kind,
and the sequence numbers order them by age within that kind and campaign.
Directories are claimed with a
non-recursive `mkdir()`, which fails rather than reusing an existing name, so a
recycled pid simply continues past whatever numbers are already on disk instead
of writing over them. Per-run work directories are namespaced the same way. The
settings of each campaign are written at the output root as
`<output>/<harness-pid>.run-info.txt`, including the `work dir:` it used.

With `--reduce steps` a capture is followed by a binary search for the smallest
`{steps}` value that still reproduces the same failure with the same seed and
port; the minimised re-run's artifacts are written to
`<repro>/minimized/`. The template must contain `{steps}` for this to work, and
the search is bounded by `--reduce-timeout` seconds.
The final replay must reproduce the same failure before it is counted or saved
as minimized. If confirmation fails, the original capture remains intact and
the trial and final replay artifacts stay in their work directories; the harness
prints their paths.

The dashboard keeps refreshing and accepts quit keys during reduction re-runs,
trace finalization, and process termination waits. Reduction remains sequential:
other runs can continue executing, but their results are collected and new runs
are launched after the current capture and reduction finish. The reducing run
retains its slot and port until then.

Core capture automatically runs `gdb` (when available on `PATH`) with
`thread apply all bt full`, using the workload's `--php` executable. Reports are
saved beside each original, minimized, or SAPI descendant core as
`backtrace.<core filename>.txt`, with stdout, stderr and completion status.
Reproducer metadata and artifacts are saved before gdb starts. The harness keeps
its UI and shutdown controls responsive during the wait, bounded to 120 seconds
per core. Failed, missing, interrupted or timed-out gdb runs preserve the core
and partial report; existing reports are never overwritten. Gdb startup scripts,
auto-loading and debuginfod downloads are disabled. No backtrace is generated
for failures that produced no core.

The kernel `core_pattern` must contain `%p` so a core produced by one concurrent
run can be matched to it by PID; the harness aborts at startup otherwise. Pass
`--no-core-check` to bypass that (core collection then becomes best-effort). A
piped `core_pattern` (systemd-coredump and similar) is allowed but cores are not
collected automatically. `--rr` requires the `rr` binary on `PATH`;
`--rr-chaos` implies `--rr` and adds `rr record --chaos`.

Use repeatable `--env NAME=VALUE` or the `harness.env` YAML list to set
variables for the child command on every run, including runs without rr.

```yaml
harness:
  env:
    - USE_ZEND_ALLOC=0
    - GLIBC_TUNABLES=glibc.malloc.tcache_count=0:glibc.malloc.perturb=165
```

Use `--rr-env NAME=VALUE` or `harness.rr-env` to enable recording and pass an
assignment to the recorded process via `rr record -v`. With both options, rr
inherits `env` and the recorded process gets `rr-env` overrides.
Both lists accept empty values, spaces, commas and equals signs. Within each
list the last assignment for a name wins, with CLI entries applied after YAML.
Saved launch commands include the assignments.

`--asan` (Linux) runs every child through `/usr/bin/env` with `LD_PRELOAD` set to
GCC's `libasan.so` (or `--asan-runtime FILE`, which implies `--asan`; match the
compiler that built the extensions), `USE_ZEND_ALLOC=0` so emalloc goes through
the instrumented allocator, `ZEND_DONT_UNLOAD_MODULES=1` for symbolized stacks,
and `ASAN_OPTIONS`/`UBSAN_OPTIONS` forced to `halt_on_error=1:log_path=stderr`
(caller options are kept; `detect_leaks=0` unless overridden). Only the inferior
PHP is instrumented, so `--php` can be an ordinary build loading ASAN-built
extensions. At startup the harness checks that PHP starts cleanly under the
preload, and skips the `core_pattern` check. `--asan` cannot be combined with
`--rr`, and refuses a Valgrind `LD_PRELOAD`. `USE_TRACKED_ALLOC=1` keeps
`memory_limit` enforced without Zend MM, so `memory` captures still work. `command.txt` holds the full `env` prefix, so it replays as-is.
`bin/asan [--php PATH] [--asan-runtime FILE] -- <PHP args>` applies the
same environment to a single direct run.

A run that exits `78` is treated as a startup failure rather than a finding: the
fuzzer rejected its command line and never executed a command, so every later run
of that template would fail identically. The harness stops the campaign, prints
the fuzzer's own error message and the exact command it was given, and exits
`78` itself — a mistyped option shows up as one legible error instead of an
endless column of failures. Nothing is captured as a reproducer for it. The
harness also refuses to start when the template's fuzzer script does not exist,
so a mistyped path is caught before any run is spawned.

When the template uses `{port}`, the harness first connects to every port in
its `--port` pool and sends a read-only `PING`, using the worker's `--host`
(default `127.0.0.1`), `--username`, and `--password`. Connect and read timeouts
are one second each. Any failure aborts startup with exit code `1`, listing
each failing endpoint and its error before jobs or campaign artifacts are
created. This checks endpoint availability for both standalone and cluster
ports; it does not validate cluster health or discover additional `--seeds`.
Templates without `{port}` are unchanged.

Stop conditions are `--runs N`, `--seconds N`, and `--reproducers N` (any that
are set; unlimited otherwise), or pressing `q`/`Esc`/`Ctrl-C` in the dashboard.
The first stop request cancels capture, trace waits, and reduction at the next
heartbeat, then sends SIGKILL to all owned run groups and detached SAPI workers,
including an in-progress reduction replay. No new reproducers or minimized
captures are collected during shutdown, even for runs that already exited.
Existing captures remain intact, and partial artifacts are retained under
`<output>/.work/<harness-pid>/` even without `--keep-work`. A filesystem operation
already in progress finishes before the next cancellation checkpoint.
Interrupting again while shutdown is running — immediately, or a quick
double-tap after the "still shutting down" hint — forces exit `130`. A lone
interrupt after the window expires re-arms the double-tap and prints the hint.
Otherwise the exit status still reflects captures already collected (or a
startup failure). The harness also cleans up descendants after ordinary runs
and on PHP shutdown. Run and time limits stop new launches while existing runs
finish; reaching the reproducer limit stops any remaining inferiors.
The TUI is used when stdout and stdin are a TTY; otherwise, or with `--no-tui`,
the harness prints a line per finished run and a periodic summary. On exit, the
TUI emits a terminal reset sequence and restores the original terminal settings,
including during PHP shutdown. The dashboard
tallies failures, crashes, timeouts, reproducers, and reductions, plus a `leaks`
count whenever `leaks` is in `--capture`, a `memory` count when `memory` is
selected, a `failed repros` count once a capture
has had to be parked under `failed/`, and an `rr aborts` count once rr has died
on a run of its own accord. The process exits non-zero when at least one
reproducer was captured. Point it only at a disposable Redis target.

### Choosing a setting at random

Options with a fixed list of values also accept `random`, which picks one of
the values that the loaded extensions actually support:

| Option | Values |
| --- | --- |
| `--serializer` | `none`, `php`, `igbinary`, `msgpack`, `json`, `phpser` |
| `--compression` | `none`, `lzf`, `zstd`, `lz4` |
| `--slave-failover` | `none`, `error`, `distribute`, `distribute_slaves` |
| `--relay-failover` | `none`, `primary`, `random_replica`, `replicas`, `all` |
| `--relay-distribute` | `none`, `random`, `random_replica`, `replicas`, `all` |
| `--relay-multikey-reordering` | `none`, `reads`, `writes`, `all` |

`any` is a synonym for `random` and is the form to use with
`--relay-distribute`, where `random` is itself a distribution mode and keeps
its literal meaning.

Pass a comma-separated subset to choose randomly from only those values. This
can exclude a known-problematic implementation while still varying the setting;
for example, this selects every serializer except msgpack:

```bash
vendor/bin/tester --serializer=none,php,igbinary,json
```

CSV subsets work for every option in the table. Unknown names and empty CSV
entries are rejected. Duplicate names are treated as one choice rather than as
weights. Values in the subset that the loaded extension does not support are
not picked, consistent with `random`; the run fails if none are supported.

Codec choices use the selected client extension: a Relay-only run can use
igbinary, LZF, ZSTD or LZ4 even when PhpRedis was built without them. Mixed-client
runs choose from the codecs supported by every selected client. Relay's optional
runtime codecs are checked on an unconnected temporary client, so missing
serializer extensions or compression libraries are excluded from automatic
choices. An explicitly named codec still reports configuration errors.

The choice is made from the run's seed before any workload client is connected, so the
same `--seed` selects the same settings and the same command stream:

```bash
# Reproducible: both runs pick the same serializer and compressor
vendor/bin/tester --serializer=random --compression=random --seed=123456

# The generated seed is reported in the result; re-run with it to reproduce
vendor/bin/tester --serializer=random --steps=500
```

The selected values are reported under `environment.clients[]` in the JSON
output. A value whose extension constant the loaded build does not define, such
as `igbinary` without igbinary support, is never picked; naming it explicitly
still fails the run.

Use `--output=json` (the default) for the complete machine-readable report,
including the seed, PHP/client versions, client classes and topology, effective
configuration, elapsed time, selected commands, per-invocation outcomes,
reply-type counts, Redis errors, captured PHP warnings, thrown exceptions,
Relay cache statistics (when a Relay client is present), and
`problematic_commands`: commands whose observed
replies were exclusively `false` even though each server involved reports the
command in `COMMAND`. Commands absent from the server are still executed to test
the client's unsupported-command handling, but are excluded from that list.
Cursor-based scan commands are also excluded because `false` is a valid terminal
reply for those client APIs; their replies remain included in the per-command
statistics.
`--output=simple` prints only concise overall statistics. `--output=detailed`
adds an aligned per-command table, a dedicated problematic-command section, and
groups the full Redis error, warning, and exception messages under the command
that produced them.
`--script-log` writes an executable PHP reproduction script containing the
concrete generated calls and the selected invocation typing declaration.
The shared invocation recorder also captures scenario setup, peer operations and
cleanup, oracle reference reads, warm reads, and every convergence poll in the
order actually invoked. Explicit poll delays are replayed with `usleep()`;
phase, client identity, elapsed time, and completion comments locate an
interrupted call. Scenario observations include `phase`, `client_id`, and
`argument_code` (concrete PHP expressions captured before the call). Reference
arguments remain variables in replay, including aliases within a call.
Recorded calls catch `Throwable` during replay so an expected exception does
not omit subsequent warm reads or cleanup; `--debug` displays those exceptions.
Auxiliary calls use the recorder directly without recursively evaluating the
oracle or dispatching command hooks. Evilresp fault controls carry setup labels
and concrete schedule arguments. Lifecycle hooks may also implement
`Hooks\ScriptSetupHook::recordScriptSetup()` to emit fault setup that ran
before the log opened. The fuzzer calls it before scenarios; it must only write
replay code, without invoking clients or drawing randomness. Evilresp uses this
to place its saved arming plan before scenario traffic. Its existing limitation
still applies: replay cannot recover the proxy command index consumed before
the log opened. External process signals and OS scheduling
still require their original fault driver or an `rr` trace.
`--catch=STRING` stops the workload as soon as a
captured Redis error, PHP warning, or exception contains `STRING`, using a
case-insensitive search. The selected output mode is still written, including
the matching diagnostic in `caught_diagnostic` for JSON output, and the process
exits with a nonzero status.

### Browsing reproducers

`bin/repros [DIR]` (default `reproducers`) is a read-only TUI over a
harness `--output` directory, one kind directory, or a single capture. It opens
with a category page showing each captured flaw type (crash, failure, sanitizer,
memory, leak, timeout) and its capture count. Enter opens the selected category;
"All captures" opens the complete list. Esc or `q` goes back from details to the
list, then to categories; `q` at categories quits (Ctrl-C quits from any page).
The TUI also rescans every second, keeping the current selection, so new
captures appear while it stays open; `r` rescans immediately. Each capture row
shows the capture's kind, minimized and original step counts (`897←5000`), and a
one-line headline of the defect, chosen by how the run was captured:

- sanitizer: the parsed ASAN/LSan/UBSan report, as the defect type, the access,
  the first frame outside the sanitizer runtime and libc with its caller, and
  where the memory was freed, for example
  `heap-use-after-free READ of size 8 in relayTryGetLong (commands.c:2936) ← relayRawHRandFieldRCmd | freed in execute_ex (php8.5)`.
- crash: a glibc assertion message from stderr, or the top frames of a gdb
  backtrace of the collected core (`--php` from `meta.json` is the binary). gdb
  runs when a capture is opened, or for every core up front with `--backtraces`.
- memory, leak, timeout, failure: the harness' diagnostics from `meta.json`, or
  the last stderr line.

Enter opens the full analysis: summary, replay command (with the minimized step
count, `rr replay` and `gdb` commands where a trace or core exists), the parsed
stacks, the sanitizer report or stderr tail, the stdout tail, and the files. `g`
groups captures within the selected category by signature (defect type plus the top three frames, without
addresses, pids, or seeds), most frequent first, so a campaign that hit one bug
35 times shows one row per distinct path to it. `--list`, `--group`, and
`--show N|ID` print the same information without the TUI, which is also the
default when stdout is not a terminal. Nothing in the reproducer directory is
written; gdb output is kept in memory.

### Differential stateful fuzzing: PhpRedis vs Relay

`diff` hunts for behavioral differences rather than crashes. Its
invariant: given identical Redis state and an identical ordered sequence of
client operations, PhpRedis and Relay should expose equivalent client-visible
behavior and leave Redis in equivalent state. Both extensions must be loaded.

Generation is separate from execution. Each case is explicit data derived from
the run seed and case index: raw `setup` commands, a `test` sequence of client
calls (`[method, args, comparison mode]`), the client options (serializer,
compression, Relay `OPT_USE_CACHE`), and the client order. The case then runs as

```text
reset -> seed -> first client  -> record replies, errors, warnings, state
reset -> seed -> second client -> record replies, errors, warnings, state
compare
```

Every reset, seed, and state inspection goes through a separate raw RESP
connection, never through a client under test, and each execution gets a
freshly connected client. The generator keeps a lightweight model of each key's
type and members so most operations are meaningful, and it aims a controlled
share at missing keys, wrong types, empty and binary values, integer and float
boundaries, out-of-range indexes, TTLs, and `MULTI`/`PIPELINE` blocks
(`--wrongtype-chance`, `--missing-chance`, `--edge-chance`, `--txn-chance`,
`--ttl-chance`). TTLs are either long or already expired, so expiration stays
deterministic. `SPOP` only pops whole sets, because a partial pop is random.

The clients start in random order per case (`--order`). Replies are
canonicalized only where Redis permits a difference: `set` mode for unordered
replies (`SMEMBERS`, `HKEYS`, `SUNION`, ...), `map` for `HGETALL`, `shape`
(count only) for random replies (`SRANDMEMBER`, `HRANDFIELD`, `ZRANDMEMBER`),
TTL tolerance (`--ttl-tolerance-ms`, default 2000) for `TTL`/`PTTL`, and
`exec:` for per-command modes inside a transaction or pipeline. Floats are
compared exactly, including `NAN`, `INF`, and `-0.0`. Exceptions compare by
class and PHP warnings by count, since the clients word their own diagnostics
differently. `getLastError()` compares exactly because that text comes from the
server. `--strict-messages` compares all diagnostic text exactly. The final
state of the case's prefix (type, contents in canonical order, PTTL) is
compared after every case, so a command that silently mutates Redis
incorrectly is caught even when its reply matches.

A divergence is re-run once to confirm it. Each client is then run twice on
its own to check self-consistency, because a client that cannot reproduce its
own behavior makes the differential verdict meaningless. Every Nth passing
case is self-checked as well (`--self-check-every`). A confirmed divergence is
re-run with a state snapshot after every operation, which identifies the first
operation that made state diverge rather than a later one that merely observed
it. It is then minimized and saved:

```text
reproducers/differential/<id>/
    case.json        the exact generated testcase
    metadata.json    seeds, prefix, order, client options, PHP/PhpRedis/Relay
                     versions, relay.* INI, server version and *max-* config,
                     first reply and first state divergence
    reproduce.php    standalone reproducer (the minimized case when possible)
    minimized.json   minimized testcase, and original.php for the full one
    report.txt       the reproducer's output at the time of the finding
```

`reproduce.php` needs nothing from this package: it hard-codes the setup and
test sequences and embeds the execution core. `php reproduce.php` cleans its
prefix, seeds, runs PhpRedis and Relay, prints `MATCH` or `DIFFERENCE` for
every command and the first state divergence, and exits `1` while the
divergence still reproduces:

```text
Command 0: hGet("fuzz:diff:3035091:7:394:k5", "821a55d2")
  MATCH
Command 1: get("fuzz:diff:3035091:7:394:k5")
  DIFFERENCE (getLastError() differs, first)
  Relay:
    false
    getLastError(): WRONGTYPE Operation against a key holding the wrong kind of value
  PhpRedis:
    false

Final state: MATCH

RESULT: DIVERGENCE reply@1
```

Override its target with `REDIS_HOST`/`REDIS_PORT` and its order with
`DIFF_ORDER=relay,phpredis`. `--replay=case.json` prints the same report from
the fuzzer, and `--minimize-case=case.json` minimizes a saved case.

The minimizer only accepts a smaller candidate while it still diverges with the
same signature (divergence kind, operation, and what differed), so it cannot
drift to a different bug. It truncates after the first divergence, removes
ranges of test operations and then setup commands with halving range sizes,
drops elements from setup collections, shortens string and list arguments, and
resets the serializer, compression, and Relay cache knobs to their defaults. The
result must reproduce three more times to be kept (`--minimize-seconds`,
default 60; `--no-minimize`).

Signatures are recorded in `<output>/signatures.txt`. A divergence whose
signature is already there, from this run or any other worker sharing the
directory, counts as a duplicate: it is not saved and does not fail the run.
`--no-dedupe` saves everything. A divergence that does not repeat on
confirmation is saved under `flaky/`, and one involving a self-inconsistent
client under `unstable/`. Neither fails the run unless `--fail-on-unstable` is
given. A client fatal error, which no handler can catch, is saved under
`fatal/` before the process exits.

Isolation: every key lives under `<prefix-root>:<worker>:<seed>:<case>:`
(default root `fuzz:diff`, worker defaults to the pid). Cleanup only `SCAN`s
and `UNLINK`s that prefix, so any number of workers can share one Redis.
`FLUSHDB`/`FLUSHALL` are never generated unless `--allow-flush` is given, and
that mode must not share a server with any other worker. `--ephemeral` starts a
private `redis-server` for the run (`--redis-server=BINARY` selects another) and
stops it afterwards, so concurrent flushing runs are safe. It replaces the
connection options. Reproducers from such a run name no port, and need
`REDIS_PORT` set to a disposable server. Standalone Redis only; this
first version does not support cluster targets.

#### Cache coherence

`--peer-chance=P` tests whether Relay drops cached data that another client
changes. At that rate, a case reads a key, writes it through a second PhpRedis
connection, and repeats the read. The ordinary comparison with PhpRedis then
exposes a stale reply.

No timing tolerance is needed. After each peer write the client under test
completes a `PING`. Redis queues the invalidation before it answers the peer,
and sends pushes and replies on one ordered connection, so by then Relay has
received the invalidation. This covers one Relay connection reading its own
cached entries. It does not cover entries cached by another connection or
process, which Relay may serve until their owner next runs a command.

A divergence that disappears with Relay's cache off is reported as `only with
the Relay cache`, has `needs_relay_cache` set in `metadata.json`, and is
deduplicated separately. Minimized cases keep that property. The summary line
counts `cache_hits`, `peer_writes`, and `peer_cached`, the peer writes that
touched a key Relay had cached. The run exits `78` if Relay is not caching at
all, and warns if no peer write reached a cached key.

`SWAPDB` is never generated: Redis sends no invalidation for it, so stale
replies after another client's `SWAPDB` are expected.

```bash
vendor/bin/diff --ephemeral --allow-flush --peer-chance 0.4 --keys 3 \
    --cases 0 --seconds 600 --keep-going
```

#### Examples

```bash
# One worker, direct
vendor/bin/diff --port 6379 --cases 1000 --keep-going \
    --serializer random --compression random --relay-cache random

# Many workers under the harness. The harness appends --seed, and {steps} is
# the number of test operations per case. A smaller value yields a prefix of
# the same case, so --reduce steps works. Either use the harness reducer
# (with --no-dedupe, or its re-runs are skipped as duplicates) or the fuzzer's
# own minimizer.
vendor/bin/harness --jobs 8 --capture failures --steps 30 \
    --port 6379 -- vendor/bin/diff --port={port} \
    --steps={steps} --cases 200

php reproducers/differential/1a2b3c4d/reproduce.php
```

It exits `0` when no new divergence was found, `1` for a divergence or a
failed run (including an unreachable target), and `78` for a rejected command
line or a missing extension. Point it only at a disposable Redis target.

### Differential cache oracle

Differential testing is disabled by default because it is a different workload
from unconstrained crash fuzzing. Enable it with an ordered client pair: the
reference client first and the Relay subject second.

```bash
vendor/bin/tester \
    --client=redis,relay \
    --differential \
    --differential-tolerance-ms=10 \
    --differential-poll-ms=1 \
    --steps=1000 \
    --seed=123456
```

The cluster equivalent is `--client=redis-cluster,relay-cluster`. Embedded
callers may also provide a cache-disabled Relay reference. Both clients must be
distinct instances using the same standalone or cluster topology, target,
serializer, compressor, and prefix.

For each atomic normal-path command marked `CACHED`, the oracle:

1. Executes the concrete generated call on the reference.
2. Executes the scheduled call on Relay and preserves that initial result in
   the ordinary invocation outcome.
3. Repeats the identical Relay call to exercise the warm-cache path.
4. If Relay differs, polls until it agrees or the configured tolerance expires.

Each `differential_outcomes` entry is classified as `matched`, `converged`, or
`divergent`. A converged result is retained with its delay and attempt count but
does not fail the CLI. A divergence survives the full tolerance and causes a
nonzero exit. Values, exact Redis errors, and exception behavior are compared;
PhpRedis and Relay exception class names are treated as an inherent client
difference, and Relay's internal exception source-location suffix is ignored,
while the semantic message is still compared. Exact observations and bounded
concrete argument summaries are included in JSON output.

Calls the reference client does not expose are skipped. Nondeterministic reads
(`SRANDMEMBER` and `HRANDFIELD`) and cache-metadata reads (`GETWITHMETA` and
`HGETWITHMETA`) are also skipped until they have command-specific comparison
rules; treating their expected value differences as stale-cache failures would
create false positives. PHP warnings are retained in each observation but are
not parity-tested because the two extensions necessarily emit different class
and call-site text.

The current first slice does not flush Relay's process-wide cache or synthesize
a populate/mutate sequence, because doing so would erase the pending
invalidation state this tolerance mechanism is intended to observe. The
initial Relay read can therefore be cold, warm, or awaiting invalidation; the
immediate repeat and convergence polling distinguish those cases. Explicit
deterministic populate/read/mutate sequences are available separately through
the opt-in `cache-hll` and `cache-collections` scenarios below.

### Stateful scenarios

Named state-machine scenarios are disabled unless selected explicitly. They run
before the random command stream, use the run seed in their key namespace, and
report every operation and postcondition in `stateful_outcomes`:

```bash
vendor/bin/tester \
    --client=relay-cluster \
    --scenarios=transaction-exec,transaction-discard,watch-unwatch-discard \
    --steps=1000 \
    --seed=123456
```

The built-in scenarios initialize and read back known values in scenario-owned
keys on every run, including repeated seeds. The transaction scenarios require
MULTI and each queued SET to return the same client object and leave it in MULTI
mode. Commit requires
exactly two successful SET replies from EXEC and verifies both writes; discard
requires a successful reply and verifies the initial value is preserved. Both
require atomic mode before reading back results. The commit scenario retains
two distinct hash tags to exercise client-managed cluster transactions.

`watch-unwatch-discard` also checks WATCH and UNWATCH acknowledgements. It is a
cleanup smoke test: it does not prove watch installation or removal, which is
what `watch-abort` and `watch-unwatch-commit` do with a second connection.

| Scenario | Sequence | Postcondition |
| --- | --- | --- |
| `transaction-exec` | MULTI, two queued SETs across two hash tags, EXEC | Two successful replies and both writes committed |
| `transaction-discard` | MULTI, queued SET, DISCARD | Successful DISCARD and the initial value preserved |
| `watch-unwatch-discard` | WATCH, UNWATCH, MULTI, queued SET, DISCARD | Both acknowledgements and a clean discard |
| `transaction-mixed-replies` | MULTI, GET (missing), SET, INCR, HGETALL, EXEC | Exactly `[false, true, 1, []]`: reply count, order, indexes, types and values |
| `transaction-cross-slot-replies` | The same sequence with one hash tag per key | The same replies after the client reassembles them across nodes |
| `transaction-error-alignment` | MULTI, SET, INCR on a list (WRONGTYPE), SET, EXEC | Three replies, the error in position 1, both writes committed |
| `transaction-queue-error` | MULTI, SET, raw `GET` with no arguments, EXEC | The rejection reaches the caller, EXEC aborts, nothing is written, the next transaction is answered correctly |
| `transaction-local-rejection` | MULTI, SET, SINTERCARD with a negative LIMIT, SET, EXEC | Exactly two replies: the locally rejected call books no queue slot |
| `watch-abort` | WATCH, a peer writes the key, MULTI, SET, EXEC | EXEC aborts and the peer's value survives |
| `watch-unwatch-commit` | WATCH, UNWATCH, a peer writes the key, MULTI, SET, EXEC | EXEC commits, which is what proves UNWATCH cleared the watch |
| `pipeline-replies` | Pipeline with heterogeneous replies, an empty pipeline, a discarded pipeline | Queue count and order, a cleanly dropped write, and an aligned atomic command afterwards |
| `queued-value-mutation` | MULTI, queued values whose caller-side inputs are then mutated and released, EXEC | The committed values are the ones that were queued |
| `disconnect-recovery` | MULTI, queued writes, `close()` with replies outstanding, reconnect | Atomic mode, no queued write applied, and the next commands answered by their own replies |
| `cache-hll` | PFADD, GET of the exact HLL keys, repeated PFCOUNT, PFADD/PFMERGE, warm and count again | Sparse/dense encodings and counts agree with server counts before and after mutation |
| `cache-collections` | Populate, partial/full warm-up, repeated targeted reads, mutate, read again | String, hash, list, set, and sorted-set replies agree with bounded known fixtures |
| `cluster-queue-error` | Interleaved commands on two verified nodes, unknown raw command on one node, EXEC | Client-specific partial commits, abort reporting, and recovery on both connections |
| `cluster-watch-abort` | WATCH on two verified nodes, peer changes one key, interleaved MULTI/EXEC | Only that node's replies become false; the other node commits; both connections recover |
| `cluster-error-alignment` | Interleaved MULTI across two verified nodes with one WRONGTYPE command | Exact reply order around the error, committed writes, and recovery on both connections |
| `lua-replies` | Three bounded EVAL/EVALSHA pairs, with one routing key and binary/empty ARGV values | Integer, binary string and nested array replies match their fixtures; EVAL primes each script on the same primary for SHA reuse without modifying keys |

The three `cluster-*` scenarios require `RedisCluster` or `Relay\Cluster`.
They route read-only `CLUSTER MYID` probes using scenario keys and require two
different node IDs before writing. Up to 128 deterministic hash tags are tried;
if discovery is unavailable or a second node cannot be found (including a prefix
that pins all keys to one slot), the outcome is `skipped`, not a coverage pass.
Every operation, discovered node ID, concrete key, reply and error is recorded.

Each scenario fails the first participant and then the second, with SET and GET
replies interleaved across nodes. Related keys on each node share one hash tag.
After each round it checks values and PING on both connections, then a fresh
transaction with distinct values and exact replies on the same client. WATCH
recovery also changes both keys again to detect watches left behind.

Queue-time failure uses an unknown command so client-side arity checks cannot
silently replace the intended server rejection. The expected EXEC behavior is
explicit for each client: PhpRedis raises a cluster EXEC error and stops at the
failing participant, so an earlier participant commits while a later one is
discarded; Relay completes the healthy participant and returns false entries
for the aborted participant. WATCH aborts require false entries in both clients.
When Relay has `OPT_THROW_ON_ERROR` enabled, the corresponding EXECABORT or
WATCH transaction-failure exception is required instead; the same exact data
and recovery checks still apply. Runtime WRONGTYPE accepts false, null, or a WRONGTYPE error in its exact reply
position. Unrelated exceptions do not count as expected transaction failures.
These checks deliberately retain client differences; they do not imply atomic
commit across the cluster.

For a disposable cluster, select the scenarios explicitly (replace the seed
address with your target; use `relay-cluster` to exercise Relay):

```bash
bin/tester --client=redis-cluster --seeds=127.0.0.1:7000 \
    --scenarios=cluster-queue-error,cluster-watch-abort,cluster-error-alignment \
    --commands=get --steps=1 --seed=42
```

They remain opt-in and need no admin or flush categories. The queue-error
scenario itself sends the one deliberate raw rejection. Keys retain their final
values; existing serializer, compression and prefix settings are preserved.


The cache scenarios exercise Relay's in-memory cache paths and also run with
PhpRedis as ordinary server-backed correctness checks, on standalone or cluster
clients. Select them with `--scenarios=cache-hll,cache-collections` and
`--serializer=none --compression=none --seed=20260914`. They run once per client
before random steps, independently of the random command filters and step limit.
They are disabled by default; `--scenarios=random` can select them too.

This first iteration requires serializer and compression `none`; other settings
produce a recorded `skipped` outcome without changing client options. Prefixes
are preserved and related keys share a hash tag. Use a disposable Redis 7+
target for the collection scenario's bit-offset and extended range forms.
Fixtures reset only their own keys on repeated runs and leave their final values
available for inspection. They do not flush the cache or require raw modes.

`cache-hll` creates 12,000 seeded elements for a dense HLL and two for a sparse
HLL, plus a known-missing key. It warms before any PFCOUNT, then rebuilds to warm
after server PFCOUNT has populated the cardinality header. It adds 2,000 new
elements and exercises both a new and an already-cached PFMERGE destination.
For Relay, reference PFCOUNT calls temporarily disable `OPT_USE_CACHE` and
restore its previous value in `finally`; all calls and option changes are logged.
The scenario checks Redis's native `HYLL` representation and its encodings.

`cache-collections` covers empty/binary/long strings, partial then complete hash
and list reads, missing fields and indices, overlapping/disjoint/identical sets
with both input orders, and separate sorted-set score and equal-score lex
fixtures. Random member replies are checked for membership and count, rather
than compared to a fixed server-random selection. Sorted-set `LIMIT` calls are
labelled as intentional cache misses. All fixtures are read again after mutation.

On Relay, targeted reads also record process-wide hit/miss/error counter deltas
in their postconditions. These are observations, not required hit counts:
cache settings, admission, eviction and other workers can affect them. A passed
scenario proves reply correctness; use those deltas and a coverage report to
verify which in-memory paths executed. Serializer/compressor and queued-mode
matrices remain subsequent experiments.

`watch-abort`, `watch-unwatch-commit`, and `cluster-watch-abort` need a second connection. The CLI
builds one lazily from the same `--client` configuration as the client under
test, so it shares its target, prefix, database and serializer, and closes it
when the scenarios finish. Embedded callers pass a `ScenarioPeers`
implementation to `Tester` (`CallableScenarioPeers` wraps a factory closure);
without one, these scenarios report `skipped`:

```php
use Mgrunder\RedisClientTester\Stateful\CallableScenarioPeers;

$peers = new CallableScenarioPeers(function (object $client): ?Redis {
    // Build a second connection configured exactly like $client.
    $peer = new Redis();

    return $peer->connect('127.0.0.1', 6379) ? $peer : null;
});

$result = (new Tester(hooks: null, peers: $peers))->run([$redis], $configuration);
```

The factory is called at most once per client, only when a scenario needs it,
and every peer it returns is closed when the scenarios finish.

Scenarios require an initially atomic client and preserve an existing caller
transaction when rejecting that precondition. Failure cleanup records DISCARD
and, when needed, UNWATCH; cleanup failures remain visible alongside the original
failure. Scenario keys retain their final values. A failed postcondition makes
the CLI exit nonzero. Clients missing a required method produce a structured
`skipped` outcome, and so does a client that cannot express the sequence: a
client without pipelining (RedisCluster), one that sends SINTERCARD instead of
rejecting it locally, one that cannot be used after `close()`, or a peer that
does not observe the scenario keyspace.

Where PhpRedis and Relay legitimately report the same server outcome
differently — an errored element inside EXEC, an aborted EXEC, a rejected
queue-time command — the postcondition accepts a documented set of replies and
records the concrete observation. Arity, ordering, mode transitions and the
committed data are always exact, and no difference between the clients is
normalized away.

The `STATEFUL` command flag is separate from scenarios. Standalone random
`MULTI`, `EXEC`, `DISCARD`, `WATCH`, `UNWATCH`, and pipeline commands are
excluded by default; use `--include=stateful` when deliberately mixing them
into the random stream. The `--include` option accepts a comma-separated list
of `admin`, `local`, `connection`, `flush`, `stateful`, and `crash`;
`--include=all` enables every listed category except `crash`.

The random `pipeline` command checks for a `pipeline()` method on the selected
client and enters only from atomic mode. This includes `Relay\Cluster` and
`RedisCluster` builds that expose the method; older cluster builds are skipped.
Subsequent random commands queue until `exec` or `discard` is selected, so keep
those commands in the workload when filtering for pipeline testing. Random
`multi` can enter from atomic or pipeline mode, allowing transaction blocks
inside pipelines on capable clients. Together with `rawcommand`, this covers
queue rejection inside a pipeline containing earlier replies (including hash
reads); nested blocks need an `exec` for the transaction and another for the
pipeline. These combinations are sampled, not guaranteed in every run. For
bounded correctness checks, use `--scenarios=pipeline-replies`: it probes
`multi(PIPELINE)` at runtime and checks mixed replies, an empty pipeline, and
discard, recording `skipped` when the client cannot enter pipeline mode.

Connection-changing commands such as `close` and `pclose` require
`--include=connection` (or `includeConnection: true` for library callers).
They are excluded by default and are no longer enabled by `--include=local`.
The catalog's `connect` entry also carries the `connection` flag;
this entry does not yet implement fuzz execution. Use `@connection` in command
filters or weights to target the group. Connection-status getters such as
`isconnected` remain in `local`. HTTP callers cannot enable this category;
the endpoint's server-side configuration controls it.

`CLIENT` is an `admin` command, enabled with `--include=admin`. It exercises
`LIST`, `GETNAME`, `SETNAME`, and `KILL` through both client methods and raw
protocol calls, including cluster node routing. Completed `LIST` replies populate
a run-owned cache, separated by client object and cluster routing key. Each
snapshot retains up to 64 clients, expires after 256 fuzz steps, and replaces
the previous snapshot for its route; at most 16 routes per client are retained.
Empty lists clear the snapshot. Errors, malformed replies, and queued
transaction/pipeline replies do not refresh it. Standalone observations are
shared across routing keys because there is only one target.

`KILL` prefers recently observed addresses and IDs, including matching and
deliberately contradictory filter combinations. It also samples every supported
`TYPE` value (`normal`, `master`, `replica`, `slave`, `pubsub`), observed `USER`
and `LADDR` filters, and kills across all types by omitting `TYPE`. `SKIPME` is
omitted or set to `yes` or `no`; an all-types kill always specifies it explicitly.
With usable targeted variants, four out of five selections choose that family;
otherwise independent filters still run without an extra lookup. These commands
can disconnect the calling connection, another stress-test worker, or replication
connections. Stale IDs and zero-match replies are legitimate fuzz outcomes;
disconnect exceptions and differences between client replies remain visible.

PhpRedis standalone uses its filter-array API; Relay uses separate arguments.
PhpRedis cluster's narrower `client()` API uses only the legacy address form.
When it has no cached address, that step executes `LIST` to seed a later step.
Enable raw execution to exercise extended filters with PhpRedis cluster.
`MAXAGE` is exercised through raw calls and Relay methods because the current
PhpRedis filter-array parser ignores it. `LADDR` requires Redis 6.2 and `MAXAGE`
requires Redis 7.4; older servers can report ordinary Redis errors for these
variants. No additional server-version lookup is performed.

Concrete arguments are logged for reproduction; debug logs also include the
observation age and route for targeted kills. Seeded choices are reproducible
given the same observations, but connection IDs and addresses are live server
state, so replaying a script later may match different connections or none.
The `connection` group is reserved for direct socket lifecycle operations;
`CLIENT` needs only the admin opt-in. For a disposable target:

```bash
bin/tester --include=admin --commands=client --seed=42 --steps=100
```

`crash` is never enabled by `all` and has to be named on its own. It selects
the deliberately process-crashing catalog entry (`Relay\Relay::crash()`), which
only exists in debug builds of the extension and segfaults the running process
by design. It is useful for verifying that a supervisor such as
`harness` captures reproducers (cores, `rr` traces) correctly:

```bash
bin/tester --include=crash --commands=crash --steps=1
```

Because the safety gates and `--commands` filters are independent, a pattern
list that does not match `crash` still excludes it: `--commands='@cached'` with
`--include=crash` never runs it.

### Boundary values and deserialization callbacks

Ordinary value generation mixes the existing random strings with a seeded
boundary corpus. It includes empty and binary strings, NUL/CRLF/high bytes,
invalid UTF-8, repeated and random bytes, numeric-looking strings, integer
limits, signed zero, infinities and NaN. Serializer-enabled clients also receive
empty/sparse/associative/nested arrays, aliased references, copied arrays, and
fixture objects. Ordinary `__toString`, `__serialize`, `__unserialize` and
`__wakeup` callbacks are included, along with occasional throwing callbacks.
These ordinary fixtures do not call client methods.

`maxValueBytes` / `--max-value-bytes=N` bounds boundary-corpus string payloads
(default **4097**, allowed **1..1048576**). Candidate lengths include 31/32/33,
255/256/257, 511/512/513 and 4095/4096/4097, restricted to this cap. Compound
fixtures use short payloads and a fixed, small number of elements and nesting
levels. Serialized framing and field names are additional bytes. The existing
`minLength`/`maxLength` settings still control ordinary random strings and
allocation-sensitive arguments; general integer and SETBIT/SETRANGE offset
generators do not draw from the integer-limit corpus. Hash fields also include
numeric-looking and binary names.

Callbacks that re-enter or mutate Redis/Relay clients are **disabled by
default**. Enable them explicitly through `allowDeserializationMutations: true`
or `--allow-deserialization-mutations`. `--include=all` does not enable them.
The opted-in fixtures call `close()`, reset the serializer with `setOption()`,
or issue DEL for the dedicated `fuzzer:{0}:deserialization-callback` key through
the currently decoding client. Normal client prefix behavior applies. They do
not exit the process. Mutations are limited to one per outer command invocation
and cannot recurse through another mutating callback.

Permission is checked both when generating fixtures and when invoking callbacks.
An object left by an opted-in run stays inert when decoded by a default run or
outside an enabled command invocation. Permission is scoped to `Command`
invocations; direct application-owned client calls do not implicitly acquire it.
The HTTP adapter keeps both the cap and mutation permission server-controlled.

For an explicitly selected disposable target, a focused workload can use:

```bash
bin/tester --commands=set,get --serializer=php --seed=42 \
    --max-value-bytes=4097 --steps=1000
# Add --allow-deserialization-mutations only when testing those known edge cases.
```

Reproduction scripts embed the fixture definitions and reconstruct references
and shared fixture objects without running serialization callbacks during
argument construction. Opted-in scripts recreate the callback context; nested
mutation calls are annotated rather than replayed a second time. These fixtures
are bounded value graphs; queued caller mutation and general cyclic/object-graph
reduction are separate workloads.

Deserialization failures can also be injected during mixed workloads with
`--deserialization-failure-chance=0.001` (`deserializationFailureChance: 0.001`
for embedded callers). The default is zero. This requires `--include=crash`
(`includeCrashing: true`); `--include=all` does not grant permission. HTTP callers
cannot override this server-side setting. Each selected step writes a temporary
fixture with a 60-second TTL, performs one to four unarmed `GET`s to warm the
cache, then arms a callback and reads it again. The existing seed determines the
injection points, failure categories, callback choice (`__unserialize` or
`__wakeup`), warm-up count and concrete keys. Replay scripts embed the fixtures
and record the arming before the failing read, including when a fatal truncates
the recording. Stored fixtures are inert in subsequent, unarmed requests.

Use PHP or igbinary serialization. Other serializers report a skipped scenario;
client serializer, compression and prefix settings are preserved. Warm-up reads
make a cache hit possible but do not guarantee cache admission with every Relay
configuration. These scenarios work with all four client classes and keep their
keys in one cluster slot.

To force a category once before the ordinary workload, select a named scenario:

| Scenario suffix (prefix with `deserialization-`) | Callback behavior |
| --- | --- |
| `random` | Seeded selection from the categories below, excluding recursion |
| `exception` | Throw `RuntimeException` |
| `error`, `type-error`, `value-error`, `parse-error` | Throw `Error`, or trigger the corresponding engine exception |
| `fatal` | Function redeclaration: an uncatchable engine fatal |
| `compile-fatal` | Invalid abstract class declaration: compiler fatal |
| `user-fatal` | `trigger_error(..., E_USER_ERROR)` (also deprecated on recent PHP) |
| `oom` | Lower PHP's memory limit to current usage plus 8 MiB, then request 16 MiB |
| `timeout` | Set a one-second PHP execution limit and consume CPU until it fires |
| `exit` | End the request with exit status 86 |
| `recursion` | Repeatedly read the same key from its callback, without a recursion guard |

Catchable failures are recorded with their concrete exception class and followed
by a recovery read. Bailouts terminate the request; they are never converted to
ordinary Redis replies. `user-fatal` remains subject to an application's custom
error handler. The OOM case tests PHP allocator exhaustion, not the OS OOM killer.
Startup errors cannot originate inside a deserialization callback. These fixtures
cover distinct failure mechanisms, not every possible exception subclass.

All these named scenarios require `--include=crash` and explicit selection;
`--scenarios=random` never adds them. Recursion is excluded from both random
failure injection and `deserialization-random`: use it only as a dedicated probe
with an external wall-clock timeout. Run terminating scenarios under `bin/harness`
or the existing SAPI supervision so workers can be replaced and diagnostics kept.
A normal `--seconds` workload limit cannot interrupt a callback that hangs.

```bash
# DISPOSABLE_REDIS_PORT must identify a disposable test server.
timeout --kill-after=2s 10s bin/tester --client=relay \
  --port="${DISPOSABLE_REDIS_PORT:?}" --serializer=php --commands=set,get \
  --seed=42 --steps=10000 --include=crash \
  --deserialization-failure-chance=0.001 --script-log=/tmp/failure-replay.php

# Force a fatal; use deserialization-recursion for the isolated recursion probe.
timeout --kill-after=2s 10s bin/tester --client=redis \
  --port="${DISPOSABLE_REDIS_PORT:?}" --serializer=php --commands=get --steps=1 \
  --seed=42 --include=crash --scenarios=deserialization-fatal
```

The local catalog also includes `_unserialize`, `_unpack` and `_uncompress`,
gated by the installed encoder/decoder methods and the existing `local` flag.
Each encodes a generated value, tests a truncated/bad-header/bad-length/trailing
or wrong-codec input, then attempts the original valid decode even after an
exception. Both calls use normal diagnostics and reproduction logging. These
are recovery probes, not cross-serializer equality assertions: JSON and PHP
serialization intentionally preserve different types and reference structures.

### Redis 8.12 commands

The catalog includes `SEXPIRE`, `SPEXPIRE`, `SEXPIREAT`, `SPEXPIREAT`,
`SPERSIST`, `STTL`, `SPTTL`, `SEXPIRETIME`, `SPEXPIRETIME`, `SADDEX`,
`BITRANGEINTARRAY`, and `BLESS`. Method calls require the installed client to
expose the method; raw coverage is available with `--raw`. Older servers may
reject these commands, and those errors remain visible in diagnostics.

Set-member handlers cover expiration conditions and second/millisecond units;
`SADDEX` also covers `MNX`, `MXX`, and `KEEPTTL`. `BITRANGEINTARRAY` varies
byte/bit ranges, `ZEROS`, and `LIMIT`.

`BLESS` requires `--include=admin` because `SET` and `CLEAR` change key eviction
protection. Its method handler consumes and logs the full `SCAN` iterator in
atomic mode, routing to one node in a cluster. In pipelines and transactions it
uses key operations instead. Raw `BLESS SCAN` samples a single page from cursor
zero. Neither path changes the default safety gates.

### Sorted-set argument coverage

ZSET generators exercise both client methods and raw protocol arguments.
ZADD selects a named, seeded corpus: NX/XX with present and missing members,
LT/GT with lower/equal/higher scores, CH with changed/unchanged scores, and
single-pair INCR combinations. It also covers duplicate members, equal scores,
zero/signed-zero, numeric score strings, infinities, mixed-case and reordered
options, and associative option arrays.

Seven of eight selections use the ordinary corpus; one of eight selects parser
edge cases such as conflicting options, null/nested/referenced options, NaN,
or INCR with multiple pairs. These names describe inputs; clients can reject,
ignore, or interpret some option structures differently. Results remain visible
through the normal diagnostics. Reproduction scripts label the ZADD variant and
preserve the referenced-option construction.

Except for the plain random ZADD variant, each selection first removes up to two
generated members and optionally installs a known score. These setup operations
use the same method/raw surface and key as the final call, and pass through the
normal hooks and reproduction logger. This adds up to two setup calls per ZADD
step, including when commands are queued. The small fixed cases use at most two
score/member pairs; the plain variant uses the configured member limit. Setup
does not replace a wrong-type key, and command errors remain part of the run.
These generators exercise branches; they do not assert a semantic model of the
returned values.

Range generators cover rank, score and lex bounds, exclusive score endpoints,
infinities, REV, WITHSCORES, and LIMIT with zero or unlimited counts. ZRANGESTORE
includes both keys and omits WITHSCORES. Union/intersection variants include
optional weights, signed/zero/fractional weights, MIN/MAX/SUM aggregation, and
WITHSCORES for reads. ZRANDMEMBER includes omitted, zero, positive and negative
counts. ZRANK/ZREVRANK use the optional method argument only when the installed
client signature supports it; their raw forms also exercise WITHSCORE.

Blocking ZSET commands retain the blocking safety gate and configured timeout.
Related multi-key operations retain their cluster hash tags. Server versions
that lack an option can still report an ordinary Redis error.

### SCAN cursor coverage

SCAN, HSCAN, SSCAN and ZSCAN retain separate method and raw iteration state for
each client object. Keys, MATCH/TYPE filters and cluster routing remain attached
to that cursor across steps. A new run configuration, changed prefix, database,
SCAN retry option or observable connection context starts a fresh iteration.
Local context getters are capability-gated and recorded; if they fail or report
a disconnected client, no cursor is retained. Both surfaces skip non-atomic
clients and discard their iteration state.

Normal method iteration starts with `null`, raw iteration with `0`. Empty
batches, including a method's `false` with a nonzero cursor, continue on the next
step. Null, integer zero and string zero finish an iteration; errors, exceptions,
invalid returned cursors and hook changes to keys/routes/filters discard it.
Raw replies retain their observed shape and value; only a two-element
cursor/batch reply with a plausible unsigned 64-bit cursor can advance raw state.
Each step issues one scan call with a bounded COUNT hint. The client retains its
configured retry/no-retry behavior; COUNT does not bound the server's reply size.

After the first ordinary sample, seven of eight selections continue normally.
The remaining selections choose a named cursor probe or early restart. Probes
include null, integer/string zero, negative and PHP maximum integers, unsigned
64-bit boundary strings and overflow, empty/invalid strings, and a referenced
cursor alias. They use separate temporary state so parser rejection cannot
poison normal iteration. Raw null/alias probes send zero, since these PHP forms
have no distinct protocol representation. The seed controls selection, and
`--script-log` records variant names and executable cursor variables.

PhpRedis cluster SCAN's method signature does not include TYPE; it is supplied
only when the selected method exposes that parameter. Raw SCAN can still send
TYPE. No cross-client cursor reuse is generated. Reconnects or topology changes
that leave all observable local context unchanged cannot be detected by these
snapshots. These generators do not assert complete key enumeration while the
dataset changes, and do not change Relay's separate `fullscan()` generator.

## Command coverage

Composer also installs `vendor/bin/coverage`, which reports the Redis
commands the catalog does not yet exercise. Unlike `tester`, it only
issues `COMMAND` and never writes, so it is safe to point at a server the
fuzzer itself must not touch.

```bash
vendor/bin/coverage --client=redis --port=6379
```

```
Command coverage for Redis (--client=redis)
Source: 127.0.0.1:6379, 242 server commands, 234 catalog commands
Covered: 188/202 (93.1%), 40 ignored

Not covered, Redis has a method for it (10):
  blpop
  brpop
  ...

Not covered, Redis has no method for it (4):
  bitfield
  ...
```

It works in three steps:

1. `COMMAND` gives the command table the target server actually implements.
   Container subcommands (`config|get`) are folded into their parent because
   the catalog has one class per top-level command.
2. Commands the catalog does not implement are matched against the ignore
   patterns in [`data/coverage-ignore.txt`](data/coverage-ignore.txt): server
   administration, replication and cluster bus internals, connection
   handshakes, stateful pub/sub subscriptions, and deprecated aliases. Patterns
   are applied only to uncovered commands, so an ignore pattern can never hide
   existing coverage.
3. What remains is split with `method_exists()` on the class named by
   `--client`. A command the client exposes a method for is a real catalog gap;
   one it has no method for cannot be fuzzed through that client at all.

`--client` selects only the class checked with `method_exists()`. The command
table is server-wide, so a cluster client type still reads `COMMAND` from the
single `--host`/`--port` node.

Useful options:

| Option | Effect |
| --- | --- |
| `--client=TYPE` | `redis`, `redis-cluster`, `relay`, `relay-cluster` (default: `redis`) |
| `--ignore=PATTERN,...` | Add shell globs to ignore; repeatable |
| `--ignore-file=FILE` | Use `FILE` instead of the shipped ignore list |
| `--no-default-ignores` | Start from an empty ignore list |
| `--commands-file=FILE` | Read command names from a file instead of connecting |
| `--quiet` | Print only the uncovered command names, one per line |
| `--json` | Emit the full report, including the covered and ignored lists |
| `--all` | Also list covered, ignored, and client-side-API commands |

`--help` lists every option and does not connect to Redis. The same report is
available in process through `Coverage\CoverageAnalyzer`, which accepts a
`ServerCommands` list, a `ClientType`, an optional `Registry`, and an optional
`IgnoreList`.

## Live command statistics

`commandstats` is a resize-aware php-tui dashboard for the calls in
`INFO commandstats`. Its first sample is the baseline, so every displayed value
is a cumulative delta since the dashboard started rather than a server lifetime
counter. Commands are sorted from most to least frequent and the dashboard packs
multiple command groups across wider terminals.

```bash
# A standalone server through PhpRedis
vendor/bin/commandstats --client=redis --host=127.0.0.1 --port=6379

# Every connected primary and replica in a cluster, sampled through Relay
vendor/bin/commandstats \
    --client=relay-cluster \
    --seeds=127.0.0.1:7000,127.0.0.1:7001 \
    --interval=0.5
```

Cluster mode runs `CLUSTER NODES` against the configured seeds, connects to
each advertised node directly, and aggregates command deltas into separate
primary and replica columns. It accepts `redis-cluster` and `relay-cluster`, or
the equivalent `redis`/`relay` with `--cluster`. Press `q`, Esc, or Ctrl-C to
leave the dashboard. Unreachable servers and partial or complete cluster
outages are shown in the dashboard without terminating it; connections and
topology discovery are retried every interval, and recovered nodes resume from
their prior counters (or establish a new baseline when first discovered). Run
`vendor/bin/commandstats --help` for all connection options.

## Minimal HTTP shim

`TesterEndpoint` is framework-neutral: give it a callable that returns one
application-owned client, or a non-empty list of clients. `handleJson()` accepts
the request query array and returns JSON without sending headers, so the same
class works in a plain PHP endpoint or inside a framework response.

```php
<?php
// public/internal-redis-fuzz.php

require dirname(__DIR__) . '/vendor/autoload.php';

use Mgrunder\RedisClientTester\Http\TesterEndpoint;
use Mgrunder\RedisClientTester\RunConfiguration;

// Replace this with your container lookup.
$client = $container->get(Redis::class);

$endpoint = new TesterEndpoint(
    clientProvider: static fn () => $client,
    configuration: new RunConfiguration(
        maxSteps: 25,
        maxSeconds: 2.0,
        commands: ['get*', 'set', 'h*'],
    ),
);

header('Content-Type: application/json');
echo $endpoint->handleJson($_GET);
```

For a framework controller, return the array from `$endpoint->handle($_GET)`
through the framework's normal JSON response helper.

The request may override only `seed`, `steps`, `seconds`, and `commands`.
Requested step/time values are capped by the server-side configuration.
Dangerous category switches, weights, generation limits, and connection details
cannot be enabled through request parameters. Protect the route with strong
authentication, restrict it to development/staging, and prefer a separate
disposable Redis target.

Example request:

```text
GET /internal-redis-fuzz.php?steps=10&seed=42&commands=get%2A%2Cset
```

## Creating clients outside an application

`ClientFactory` is available when the application does not already own a
configured connection:

```php
use Mgrunder\RedisClientTester\ClientConfiguration;
use Mgrunder\RedisClientTester\ClientFactory;
use Mgrunder\RedisClientTester\ClientType;

$relay = (new ClientFactory())->create(new ClientConfiguration(
    type: ClientType::Relay,
    host: '127.0.0.1',
    port: 6379,
    timeout: 1.0,
    readTimeout: 1.0,
    auth: ['username', 'password'],
    serializer: 'igbinary',
    compression: 'zstd',
    prefix: 'fuzz:',
));
```

`ClientType` values are `redis`, `redis-cluster`, `relay`, and
`relay-cluster`. Cluster configurations use `seeds` in `host:port` form.

### TLS connections

Use `--tls` with a server's TLS port. It applies to all selected client types,
cluster discovery seeds, topology probes, and stateful peer connections:

```bash
bin/tester --client=redis,relay --host=localhost --port=6380 \
    --tls --tls-options='{"cafile":"/absolute/path/ca.crt"}' \
    --commands=get,set,del --steps=1000 --seed=42

bin/tester --client=redis-cluster,relay-cluster \
    --seeds=localhost:7000,localhost:7001 --tls \
    --tls-options='{"cafile":"/absolute/path/ca.crt"}' \
    --commands=get,set,del --steps=1000 --seed=42
```

`--tls-options` accepts a JSON object of PHP SSL context options and implies
`--tls`. Booleans must be JSON booleans, for example `{"verify_peer":false}`.
Verification remains at the client's secure defaults unless explicitly changed.
For mutual TLS, include `local_cert` and `local_pk` alongside `cafile`; use
`peer_name` when the certificate name differs from the connection host.
Options are forwarded without normalizing client differences. PhpRedis uses PHP
streams; Relay supports the options implemented by the loaded extension (the
current branch supports `cafile`, `local_cert`, `local_pk`, `peer_name`,
`verify_peer`, and `verify_peer_name`). Ports are never changed automatically.
Use TLS-enabled cluster ports and ensure discovered nodes advertise reachable
TLS ports. Explicit `tls://` hosts/seeds are also accepted; `--tls` upgrades
plain hosts and `tcp://` endpoints and rejects Unix sockets.

The same flags work with `coercive`, `diff`,
`subscribe`, `killer`, `coverage`, and
`commandstats`. The differential runner encrypts its neutral RESP
connection as well as both client connections. Command statistics and killer
connections use TLS for discovered nodes too.

For harness campaigns, put TLS flags on the worker command after `--`; the
startup availability check inherits them:

```bash
bin/harness --port 6380 -- \
    bin/tester --client=relay --host=localhost --port={port} \
    --tls-options='{"cafile":"/absolute/path/ca.crt"}' \
    --commands=get,set,del --steps={steps} --seed={seed}
```

TLS can be combined with existing multi-worker, saturation, and subscription
workloads to exercise Relay's TLS invalidation worker. Enabling TLS alone does
not assert that invalidations were processed while idle; that needs a workload
with an idle reader and concurrent writes.

Library callers can configure the same transport explicitly:

```php
use Mgrunder\RedisClientTester\TlsConfiguration;

$relay = (new ClientFactory())->create(new ClientConfiguration(
    type: ClientType::Relay,
    host: 'localhost',
    port: 6380,
    tls: new TlsConfiguration(enabled: true, options: [
        'cafile' => '/absolute/path/ca.crt',
        'local_cert' => '/absolute/path/client.crt',
        'local_pk' => '/absolute/path/client.key',
    ]),
));
```

Factory-created clients retain their TLS configuration for explicit reconnects
and generated command scripts. Differential reproducers also retain the TLS
host and options. Certificate paths must exist on the replay machine; scripts
contain the supplied context, including any passphrase. Application-owned
clients can still be passed directly to `Tester`; their certificate options
cannot be recovered through client getters for script logging or reconnects.

### Legacy cluster failover

`--slave-failover` sets `OPT_SLAVE_FAILOVER` on both `redis-cluster` and
`relay-cluster`. It accepts `none` (primary reads only), `error` (try replicas
when the primary fails), `distribute` (random reads across primary and replicas),
and `distribute_slaves` (replica reads only). Omitting it leaves the client default.

Use `--slave-failover=random` (or `any`) to choose a mode once per invocation,
or a subset such as `--slave-failover=none,error`. Without `--seed`, each run
generates a seed and may choose a different mode; a fixed seed repeats the choice.
All cluster clients in the invocation receive the same selected mode.
Standalone clients ignore it; a run with no cluster clients prints a warning.

Library callers can pass a concrete mode as `ClientConfiguration(slaveFailover:
'error', type: ClientType::RedisCluster)`. For seeded random selection, pass
`OptionChoices::resolve('random', OptionChoices::SLAVE_FAILOVER, 'slave failover')`
after calling `mt_srand()`.

Relay maps the legacy mode onto its failover and distribution settings. When
combined, `--slave-failover` is applied first, then explicit `--relay-failover`
and `--relay-distribute` values override their respective settings. Each
`setOption()` result is checked. The observed legacy value appears under
`environment.clients[].slave_failover` (possibly `false` for a modern Relay
combination with no legacy equivalent). Reproduction scripts preserve the
concrete legacy mode and Relay's modern cluster settings.

### Relay cluster options

`RelayClusterOptions` carries the Relay-only `Relay\Cluster` tuning options.
Modes are given as names so a configuration can be built and validated without
the Relay extension loaded; the matching `Relay\Cluster` constants are resolved
when the client is created. Passing them with any other `ClientType` is an
error rather than a silent no-op.

```php
use Mgrunder\RedisClientTester\RelayClusterOptions;

$cluster = (new ClientFactory())->create(new ClientConfiguration(
    type: ClientType::RelayCluster,
    seeds: ['127.0.0.1:7000', '127.0.0.1:7001', '127.0.0.1:7002'],
    relayCluster: new RelayClusterOptions(
        failover: 'all',
        distribute: 'random',
        nodeReadTimeout: 0.25,
        multikeyReordering: 'all',
    ),
));
```

| Setting | Option | Modes |
| --- | --- | --- |
| `failover` | `Cluster::OPT_FAILOVER` | `none`, `primary`, `random_replica`, `replicas`, `all` |
| `distribute` | `Cluster::OPT_DISTRIBUTE` | `none`, `random`, `random_replica`, `replicas`, `all` |
| `nodeReadTimeout` | `Cluster::OPT_NODE_READ_TIMEOUT` | Seconds; `0.0` disables the override |
| `multikeyReordering` | `Cluster::OPT_MULTIKEY_REORDERING` | `none`, `reads`, `writes`, `all` |

`RelayClusterOptions` takes concrete mode names only. The CLI expands `random`
and `any` into a mode before constructing it; in-process callers that want the
same behavior can call `OptionChoices::resolve()` after seeding `mt_srand()`.

Each option is applied with `setOption()` and the return value is checked, so a
Relay build that does not understand an option fails the run instead of leaving
the caller believing it took effect. A constant the loaded Relay does not define
is reported the same way. The applied values are read back with `getOption()`
and reported under `environment.clients[].relay_cluster` in the result.

The equivalent CLI options are `--relay-failover`, `--relay-distribute`,
`--relay-node-read-timeout`, and `--relay-multikey-reordering`; they require
`--client=relay-cluster`. When a run does not select a Relay cluster client,
supplied Relay cluster options are ignored with a warning so the same invocation
can be reused while switching between standalone and cluster clients.

```bash
vendor/bin/tester \
    --client=relay-cluster \
    --seeds=127.0.0.1:7000,127.0.0.1:7001,127.0.0.1:7002 \
    --relay-failover=all \
    --relay-distribute=random \
    --relay-node-read-timeout=0.25 \
    --relay-multikey-reordering=all \
    --steps=1000 \
    --seed=123456
```

## Custom run configuration

All settings are constructor arguments on the immutable `RunConfiguration`:

| Setting | Default | Meaning |
| --- | ---: | --- |
| `maxSteps` | `100` | Maximum executed operations; `0` disables this limit |
| `maxSeconds` | `0.0` | Wall-clock limit; `0` disables this limit |
| `seed` | generated | Seed returned in the result for reproduction |
| `keys` | `100` | Size of each generated key namespace |
| `keySkew` | `0.0` | Finite, non-negative Zipf popularity exponent; `0` is uniform |
| `keyReadGroups` | `[]` | List of `KeyReadGroup(weight, readAffinity)` objects; empty means no read/write bias |
| `shards` | `16` | Number of cluster hash tags used in generated keys |
| `members` | `10` | Maximum generated list/set/hash/zset member count |
| `minLength` | `4` | Minimum generated string length |
| `maxLength` | `32` | Maximum generated string length |
| `maxKeysPerCommand` | `10` | Maximum generated keys for multi-key commands |
| `maxPrefixLength` | `0` | Maximum randomized client prefix length; `0` disables |
| `wrongTypeChance` | `0.0` | Chance from `0.0` to `1.0` of selecting a wrong key type |
| `crossSlotChance` | `0.0` | Chance from `0.0` to `1.0` of forcing a `CROSSSLOT` error; cluster only |
| `saturateChance` | `0.0` | Chance from `0.0` to `1.0` of running a Relay cache-saturation event after a fuzz step |
| `saturateSteps` | `null` | Maximum whole-key reads per saturation event; `null` makes one complete key-space pass. `Fast` mode requires it and splits `saturateTarget` into that many bitmaps |
| `saturateTarget` | `null` | Target Relay `memory.used` byte count; overrides `saturateSteps` and stops after one key-space pass if unmet |
| `saturateMode` | `SaturationMode::Natural` | `Natural` reads existing values; `Seeded` writes generated values before reading them; `Churn` writes generated values, then reads them through partial cached commands around an optional whole read; `Fast` grows one `SETBIT` bitmap per step and reads it back, and requires `saturateTarget` and `saturateSteps` |
| `invocationMode` | `InvocationMode::Strict` | Typing mode used at the client method-call boundary |
| `commands` | `[]` | Command name, glob, and flag filters |
| `commandGroups` | `[]` | Additional lists of command filters, ANDed with `commands` and each other; positives within each list use OR |
| `weights` | `[]` | Command or flag weights |
| `raw` | `false` | Also run commands through `rawCommand()` |
| `rawChaos` | `false` | Enable raw-protocol calls with a real command name and arbitrary scalar arguments |
| `includeBlocking` | `false` | Include blocking commands |
| `includeLocal` | `false` | Include client-local state changes, including runtime option mutation and Relay cluster slot-cache invalidation |
| `includeConnection` | `false` | Include connection-changing commands such as `close` and `pclose` (CLI: `--include=connection`) |
| `includeAdmin` | `false` | Include administrative commands |
| `includeFlush` | `false` | Include `FLUSHDB` and `FLUSHALL` |
| `includeCrashing` | `false` | Include deliberately crashing commands (CLI: `--include=crash`, never enabled by `--include=all`) |
| `scriptLog` | `null` | Optional executable reproduction script path |
| `catchPattern` | `null` | Case-insensitive Redis error, warning, or exception substring that stops the run after a match |
| `differential` | `false` | Enable ordered reference-versus-Relay cache-read comparisons |
| `differentialToleranceMs` | `10.0` | Maximum time for a mismatched Relay read to converge before it is divergent |
| `differentialPollIntervalMs` | `1.0` | Delay between Relay convergence attempts |
| `scenarios` | `[]` | Named seeded state-machine scenarios to run before random steps |
| `includeStateful` | `false` | Include standalone stateful commands in random fuzzing |

At least one of `maxSteps` or `maxSeconds` must be greater than zero.

### Hot keys and read/write affinities

All fuzzer entrypoints, including `bin/coercive`, support seeded
key popularity and persistent read/write preferences. They are disabled by
default, preserving the existing seeded selection sequence.

For a disposable target you have selected, add these workload options:

```bash
--keys=10000 --key-skew=1.1 \
--key-read-group=4:0.95 \
--key-read-group=2:0.50 \
--key-read-group=4:0.05 \
--seed=12345
```

`--key-skew` weights key ranks by `1 / rank^skew`, starting at rank 1.
Larger exponents concentrate traffic on fewer keys. A seeded shuffle assigns
these ranks to key IDs once, so the lowest-numbered key is not always hottest.
Very large exponents can make tail weights round to zero in floating-point
arithmetic.

Each repeatable `--key-read-group=WEIGHT:AFFINITY` defines a relative share of
keys with a particular read preference. The example independently assigns
each key a 40% chance of belonging to the mostly-read group, 20% to the mixed
group, and 40% to the mostly-written group. These are expected shares, not
exact quotas, especially in small keyspaces. Assignments persist for the run
and are independent of popularity rank, producing both hot read-heavy and
hot write-heavy keys.

Weights must be finite and positive; affinities must be finite and strictly
between 0 and 1, keeping both reads and writes possible for each group.
Popularity and affinities can be enabled independently: omit the groups for
plain Zipf selection, or leave skew at zero for affinities with uniform base
popularity.

The library equivalent is:

```php
use Mgrunder\RedisClientTester\KeyReadGroup;
use Mgrunder\RedisClientTester\RunConfiguration;

$configuration = new RunConfiguration(
    seed: 12345,
    keys: 10000,
    keySkew: 1.1,
    keyReadGroups: [
        new KeyReadGroup(weight: 4.0, readAffinity: 0.95),
        new KeyReadGroup(weight: 2.0, readAffinity: 0.50),
        new KeyReadGroup(weight: 4.0, readAffinity: 0.05),
    ],
);
```

Command selection and `--weight` retain their existing meaning. Reads select
keys with weight `popularity * affinity`; writes use
`popularity * (1 - affinity)`. Each table is normalized separately, so an
affinity of `0.95` does **not** guarantee that 95% of a key's accesses will be
reads. The command mix also affects that ratio and the combined popularity
curve. These settings bias attempted accesses; they do not guarantee existing
values, successful writes, cache hits, or particular Redis outcomes.

The command's `WRITE` or `DELETE` flag takes precedence over `READ`, so
`GETDEL` and `GETEX` use write affinities. Commands with neither flag use base
popularity. Every generated key in a command uses that command's category;
source/destination roles are not modeled separately. Multi-key commands draw
once per generated key, with replacement, and hot keys can appear repeatedly.
Scans, exact key lookups, dedicated saturation keys, and named stateful
scenarios retain their existing key selection.

One profile is shared across type namespaces and cluster hash tags: the same
numeric key ID has the same rank and affinity in each namespace. Slot
selection remains unchanged, including same-slot constraints, client-split
commands, and deliberate `--crossslot-chance` errors. This models hot keys
within each tag, rather than hot cluster nodes.

Alias tables take O(keys) setup and memory, built on the first generated key,
and O(1) time per draw. No per-key objects or per-shard tables are allocated.
Profile construction and access selection use separate seed-derived random
streams independent of the catalog's global random generator. The same seed,
configuration, and sequence of access categories reproduce the same key IDs;
forked runs use each child's reported seed. JSON reports include `keySkew`
and the concrete groups, and script logs continue recording actual arguments.
HTTP profiles are server-controlled and cannot be overridden by request
parameters.

Command filters are case-insensitive:

- `get` matches one command.
- `get*` uses shell-style glob matching.
- `@read` selects commands with the read flag.
- `@common` selects a curated set of everyday Redis commands.
- `-getex` or `-@scan` excludes a name or flag.
- Within each group, positive filters are ORed, then negative filters are removed.
- Repeated `--commands` arguments are ANDed in `tester`,
  `coercive`, and `commands`. Previously, only the last
  occurrence was used. A single occurrence keeps its existing behavior.
- Exclusion-only groups narrow the selection; empty groups impose no restriction.
  An empty final selection reports an error.

For example, select common commands that either invalidate or read the cache:

```bash
bin/coercive --commands='@common' --commands='@invalidating,@cached'

# Preview the same intersection without connecting to Redis:
bin/commands --commands='@common' --commands='@invalidating,@cached'
```

`@common` is a judgment-based workload category, not a
measured popularity ranking. It covers routine string reads/writes and counters,
key deletion/existence/expiry, basic hash and set operations, list queues and
ranges, basic sorted-set operations, scans, and ping. It includes `get`, `set`,
`mget`, `mset`, `hgetall`, `hmset`, `sadd`, `smembers`, and `sismember`; use
`bin/commands --commands=@common` for the full list. Membership does
not enable safety categories: `blpop` and `brpop` still require blocking opt-in.

Embedded callers keep the existing OR semantics of `commands` and can supply
additional AND groups with `commandGroups`:

```php
$configuration = new RunConfiguration(
    commands: ['@common'],
    commandGroups: [['@invalidating', '@cached'], ['-set']],
);
```

Run reports retain these groups in `configuration.commandGroups`. HTTP endpoint
groups are server-controlled and remain in force when a request supplies a
`commands` filter. A requested filter is ANDed with the server's own `commands`,
so it can only narrow the selection, and `seconds=0` keeps the server's limit.

Supported flags are `read`, `write`, `delete`, `flush`, `blocking`, `cached`,
`invalidating`, `expire`, `select`, `admin`, `scan`, `local`, `crash`,
`crossslot`, `stateful`, `connection`, and `common`.
Safety category switches are applied after name filters, so
explicitly naming `flushall` still requires `includeFlush: true`.

Weights use command names or flags:

```php
use Mgrunder\RedisClientTester\RunConfiguration;

$configuration = new RunConfiguration(
    commands: ['@read', 'set', 'del'],
    weights: [
        '@read' => 4.0,
        'set' => 2.0,
        'del' => 0.25,
    ],
);
```

## Cluster hash slots and `crossSlotChance`

### The mechanism

Generated cluster keys carry a hash tag, so the tag alone decides the slot:

```
string:{7}:42
       ^^^ only this is hashed to a slot
```

Redis rejects a multi-key command whose keys live in different slots with
`CROSSSLOT Keys in request don't hash to the same slot`, so a fuzzer that
scattered keys at random would spend most of its cluster budget getting that
one error back instead of exercising real command paths.

The fuzzer therefore opens a *slot scope* for each step, before the selected
command builds any arguments, and every key generated inside that step follows
one policy (`Mgrunder\RedisClientTester\Commands\SlotPolicy`):

| Policy | Applies to | Generated keys |
| --- | --- | --- |
| `SameSlot` | commands Redis requires to be single-slot | share one random hash tag |
| `Unconstrained` | commands flagged `Command::CROSSSLOT` | each picks its own random tag |
| `CrossSlot` | a single-slot command that lost the `crossSlotChance` roll | rotate through distinct tags |

`Command::CROSSSLOT` marks the commands PhpRedis and Relay split across cluster
nodes by slot themselves, rather than handing straight to one node: `DEL`,
`MGET`, `MSET`, `MSETNX`, and `UNLINK`. Those five are deliberately given
mixed-slot key sets, because the per-node splitting and reply-reassembly code
is the interesting target. Every other multi-key command stays inside a single
slot by default. Select them with the `@crossslot` filter:

```bash
bin/tester --client=redis-cluster --seeds=127.0.0.1:7000 --commands=@crossslot
```

The scope is opened by the runner, so an embedded caller driving commands
directly should call `FuzzConfig::beginCommand($command)` once per normal
command, or `FuzzConfig::beginCommand($command, raw: true)` before calling
`fuzzRaw()`. The raw form also prepares the routing key required by
`RedisCluster::rawCommand()` and `Relay\Cluster::rawCommand()`. Without a scope,
every generated key picks its own tag
(`Unconstrained`), which is the pre-existing behavior.

Hash tags come from the `shards` setting: `shards: 16` means keys are spread
over 16 distinct tags. It is a *tag* count, not a count of cluster nodes; the
cluster maps those tags onto however many nodes it has.

### Tuning the knob

`crossSlotChance` is the probability that a single-slot command is deliberately
handed keys in different slots anyway, which makes the server return
`CROSSSLOT`. The point is the client-side cleanup path after a partially built
multi-node command fails — rarely hit in normal use, and a good place for leaks
and dangling state.

It behaves like `wrongTypeChance`: a float from `0.0` to `1.0`, rolled once per
step, and out-of-range values are clamped by `FuzzConfig::setCrossSlot()`
(`RunConfiguration` rejects them outright instead).

```php
use Mgrunder\RedisClientTester\RunConfiguration;

$configuration = new RunConfiguration(
    maxSteps: 100000,
    crossSlotChance: 0.05,
);
```

```bash
bin/tester --client=redis-cluster --seeds=127.0.0.1:7000 \
    --crossslot-chance=0.05 --steps=100000
```

Guidance for choosing a value:

- `0.0` (default) — no forced errors. Use for throughput runs and whenever the
  target is not a cluster.
- `0.01` to `0.05` — a normal mixed run. Most steps still do real work, and
  error handling gets exercised steadily over a long run.
- `0.1` to `0.25` — leak hunting under Valgrind or ASan, or reproducing a
  suspected cleanup bug. Expect a large share of replies to be errors.
- `1.0` — every multi-key single-slot command errors. Useful only with a narrow
  `commands` filter to isolate one command's failure path.

Two settings interact with it:

- `crossSlotChance` only has an effect when a cluster client is in the run and
  `shards` is greater than `1`. A single shard cannot produce two slots, and in
  standalone runs the roll is skipped entirely.
- `maxKeysPerCommand` sets how many keys a scattered command spreads over. When
  it exceeds `shards`, the rotation wraps and reuses tags; the command still
  spans several slots and still errors.

The result reports how often the roll actually fired, so a run can be checked
against the configured rate:

```json
{
    "steps": 100000,
    "cross_slot_steps": 4983
}
```

Note that this counts steps *selected* for scattering. Commands taking a single
key through normal client methods produce a valid request regardless, so the
number of `CROSSSLOT` errors returned can be lower than this count. For raw
cluster calls, the forced policy deliberately chooses a routing tag different
from the first generated key, allowing a one-key command to exercise the
wrong-node path too.

The runner seeds PHP's process-global Mersenne Twister because the extracted
command implementations use `rand()`/`mt_rand()`. The selected seed and concrete
arguments are reproducible when the same PHP/client versions, server topology,
configuration, and initial Redis state are used. Avoid unrelated calls to
`rand()` in the same process while a run is active.

## Relay cache saturation

Cache saturation is an opt-in Relay-only workload that runs alongside normal
fuzz steps. After each normal step, `saturateChance` is rolled using the seeded
workload RNG. A successful roll reads complete values from the fuzzer's known
key namespaces through a randomly selected `Relay\Relay` or `Relay\Cluster`
client:

- strings with `GET`
- lists with `LRANGE key 0 -1`
- sets with `SMEMBERS`
- hashes with `HGETALL`
- sorted sets with `ZRANGE key 0 -1 WITHSCORES`

The default `natural` mode only performs those reads. The `seeded` mode first
writes the selected key with the corresponding normal command (`SET`, `RPUSH`,
`SADD`, `HSET`, or `ZADD`) using the configured string lengths, member limit,
serializer, compression, and prefix behavior, then immediately performs the
whole-value read. Seeded mode intentionally mutates only the fuzzer's known key
namespaces and is more efficient when the goal is to fill an otherwise sparse
Relay cache.

The `churn` mode writes each key like `seeded`, then reads it through a
random partial cached command, the whole-value read above half of the time, and
a second random partial command. Relay caches more than whole values: length
replies (`STRLEN`, `LLEN`, `SCARD`, `HLEN`, `ZCARD`), member existence
(`EXISTS`, `SISMEMBER`, `SMISMEMBER`, `HEXISTS`), individual hash fields
(`HGET`, `HMGET`), and ranges (`LRANGE`, `ZRANGEBYSCORE`, `ZREVRANGE`) each
store a partial entry. The other probes (`GETRANGE`, `GETBIT`, `BITCOUNT`,
`BITPOS`, `TYPE`, `MGET`, `LINDEX`, `LPOS`, `SRANDMEMBER`, `HKEYS`, `HVALS`,
`HSTRLEN`, `HRANDFIELD`, `ZSCORE`, `ZRANK`, `ZREVRANK`, `ZCOUNT`, `ZMSCORE`) are
answered only from an existing entry. A churn step therefore usually creates a
partial entry, replaces it with a whole value, and then answers from whichever
shape survived. Skipped whole reads leave partial entries for the normal
workload to hit and invalidate. Each probe is recorded as its own saturation
outcome named `saturate:churn:<command>`, so a step yields two or three
outcomes. `saturateSteps` and `saturateTarget` count keys, as in the other
modes.

The `fast` mode ignores the generated key space and the read table above. Each
step grows one dedicated bitmap with `SETBIT key offset 1` and immediately reads
the whole value back with `GET`, which is the cheapest deterministic way to move
a known number of bytes into Relay's cache. It is the right mode for exercising
eviction, where the goal is to reach `relay.maxmemory` quickly and repeatedly
rather than to exercise value shapes.

No `SCAN`, `KEYS`, or `TYPE` calls are needed. Standalone passes cover each of
the five type namespaces across `keys`; cluster passes additionally cover every
configured hash tag from `shards`. The client prefix, serializer, and
compression settings continue to apply normally.

When `saturateSteps` is `null`, one event makes a complete pass. When it is set,
the event performs at most that many reads and the next event resumes at the
following key. `saturateTarget` overrides that step limit: Relay's global
`Relay\Relay::stats()['memory']['used']` value is checked before the event and
after every read, and the event stops once it reaches the requested byte count.
If the target cannot be reached, the event ends after one complete pass over the
known key space. Saturation reads do not consume the normal `maxSteps` budget,
but the wall-clock `maxSeconds` deadline can truncate a batch. At least one Relay
client is required when the chance is nonzero. A selected client that is
currently in a transaction or pipeline is skipped so saturation reads cannot
alter its queued workload.

`fast` mode reads `saturateSteps` differently: it is the granularity of one
event, not a per-event cap. The target is divided by the step count, rounding
up, and each step writes and reads one bitmap of that size, so a 10 MiB target
with 10 steps writes ten 1 MiB keys and the same target with 100 steps writes a
hundred 100 KiB keys. Both `saturateTarget` and `saturateSteps` are therefore
required; a run without them is rejected before connecting. The bitmap keys are
named `saturate:<bytes>:<index>`, outside every generated key namespace, and
cluster runs tag them as `saturate:{0}:<bytes>:0`, `saturate:{1}:<bytes>:1`, ...
so a pass spreads across the configured shards. The size is part of the name
because `SETBIT` never shrinks a string, so a smaller chunk would otherwise
inherit whatever a larger earlier run left on the server. Every event restarts
at the first key, so the server-side key space stays bounded and a run refills
the same keys after Relay evicts them. Memory is still checked before the event and after every
step, so an event that starts at or above the target does no work at all.

What a `fast` event actually costs in cache bytes depends on Relay's own
configuration, notably `relay.maxmemory`, `relay.maxmemory_pct`, and
`relay.eviction_policy`: a target above the eviction threshold will keep
evicting and refilling instead of settling, which is usually the point when
testing eviction. Relay's default policy is `noeviction`, so set
`relay.eviction_policy=lru` or `random` to evict at all. A serializer or compressor is still applied to the `GET`,
which sees raw bitmap bytes it did not write, so `fast` runs against a
serializing client will report the corresponding client warnings or errors.

```bash
bin/tester --client=relay --steps=100000 \
    --saturate-chance=0.05 --saturate-mode=fast \
    --saturate-target=16m --saturate-steps=10
```

```php
use Mgrunder\RedisClientTester\RunConfiguration;
use Mgrunder\RedisClientTester\SaturationMode;

$configuration = new RunConfiguration(
    maxSteps: 100000,
    saturateChance: 0.02,
    saturateTarget: 100 * 1024 * 1024,
    saturateMode: SaturationMode::Seeded,
);
```

```bash
bin/tester --client=relay --steps=100000 \
    --saturate-chance=0.02 --saturate-target=100m --saturate-mode=seeded
```

The CLI accepts an integer byte count, a case-insensitive `k`, `m`, `g`, or `t`
suffix, or a percentage from greater than `0%` through `100%`. Suffixes use
powers of 1024, so `100m` is 104,857,600 bytes. A percentage such as `95.2%` is
resolved once at startup against `Relay\Relay::stats()['memory']['total']` and
rounded to the nearest byte. The resolved byte count is recorded in the run
configuration and reproduction log.

```bash
bin/tester --client=relay --steps=100000 \
    --saturate-chance=0.02 --saturate-target=95.2% --saturate-mode=seeded
```

The result includes `saturation_events`, `saturation_reads`, and detailed
`saturation_outcomes`. Saturation calls also pass through the standard warning,
Redis-error, exception, catch-pattern, and reproduction-script machinery.
Invocation hooks and guards apply to them too: a read is left out of
`saturation_outcomes` when a hook rejects it or the write that seeds it, and a
hook that throws aborts the run.

## Development

```bash
composer install
find src tests bin -type f -exec php -l {} +
vendor/bin/phpstan analyse --debug --no-progress
vendor/bin/phpunit
bin/tester --help
bin/harness --help
bin/commands --help
bin/coverage --help
bin/commandstats --help
```

PHPStan runs at level `max`. PHPUnit unit tests do not require a Redis server.
Run live integration checks only against an explicitly selected disposable
standalone instance or cluster.

## Isolated compatibility testing

`bin/compatibility` compares the same concrete command sequence in two separate
PHP processes. This supports two PhpRedis shared objects, PhpRedis versus Relay,
RedisCluster versus Relay\Cluster, or two builds of Relay. The two clients must
use the same topology. A coordinator with the package's normal dependencies
launches each worker with its own PHP executable, ini and extension arguments.

```bash
bin/compatibility \
  --php-args='-n -d extension=/absolute/path/redis-6.3.0.so' \
  --php-args2='-n -d extension=/absolute/path/redis-6.4.0RC1.so' \
  --client=redis --client2=redis --steps=1000 --seed=42 \
  --commands=set,get,mset,mget,del,hset,hget,hgetall,sadd,smembers,lpush,lrange,zadd,zrange
```

Use `--client=redis-cluster --client2=relay-cluster` for a cluster comparison.
Relay workers must load the required PhpRedis extension as well as Relay. Use
`--php`/`--php2` for different PHP executables, `--php-ini`/`--php-ini2` for ini
files, or repeat `--php-args`/`--php-args2` for shell-style startup arguments.
The second side's startup arguments and ini are independent, not inherited.
Random startup choices use the existing harness syntax and the workload seed.
Codec choices are resolved by the first worker and replayed by name on both sides;
an unsupported codec on the second side is a startup error. Startup warnings and
missing client classes fail preflight before any Redis server starts. `--catch`
is rejected because it would stop generation before comparison.

The runner **creates and owns its targets**: one standalone Redis or three cluster
primaries, bound to loopback with a private password, no persistence, and fresh
ports for every comparison. Redis 7+ must be available as `redis-server` (override
with `--redis-server`). Existing `--host`, `--port` and `--seeds` are rejected.
Concurrent jobs never share data, even when `--include=flush` explicitly enables
`FLUSHDB` or `FLUSHALL`. Each worker starts after a synchronous reset of every
primary. Servers stop when the comparison finishes; the harness also kills their
process group on forced shutdown. This is local process isolation, not a security
boundary against other programs running under the same OS account.

Generation uses the normal tester's seed, steps, key/member sizes, weights,
wrong-type and cross-slot chances, serializers, compressors, prefixes, raw
protocol option, and strict/coercive invocation mode. The generated arguments
are frozen without calling object serialization callbacks, then replayed through
both clients. The second side never regenerates arguments from its replies.
Only one client is allowed per side. Workloads requiring forks, hooks, saturation,
stateful scenarios, connection changes, expiration, random server choices, scan
cursors, stream IDs, server metadata, vector search, unsorted geo/SORT results,
or arbitrary Lua/raw chaos are currently
excluded or rejected. Methods the first client has but the second lacks (for
example Relay-only methods when comparing Relay against PhpRedis) are excluded
from generation and listed in `report.json` as `excluded_missing_on_client2`. The selected command filters still apply; selecting only
excluded commands fails rather than silently running another workload.

Replies retain PHP types, nested ordered values, duplicate members, and object
properties. Command metadata declares unordered results: set results and hash
key/value lists are sorted, while `HGETALL` maps retain field/value associations.
`HMGET` replies keep request order.
Raw `HGETALL` sorts field/value pairs. Warnings, exceptions and Redis errors are
compared separately; only corresponding client class names are normalized.
Final state is inspected through neutral RESP connections, including all keys
in database zero on every primary, with logical ordering for sets and hashes.
Data-dependent database switching is excluded.

A difference must survive another replay on each client before it is classified
as compatibility. By default, chunk removal and then individual-call removal
try to preserve its command/diagnostic or state signature for 30 seconds
(`--minimize-seconds`; a started trial may finish after that budget). The minimized
case is checked again for stability. `--no-minimize` retains the complete case.
`--worker-timeout=60` bounds each generation/replay worker; crashes and timeouts
remain separate outcomes, never ordinary Redis replies. A minimization candidate that
crashes or times out a worker is treated as not reproducing the divergence, so
the stable difference is still reported. `reproduce.sh` is written before the
first replay, so a crash or timeout there still leaves a runnable reproducer.

Artifacts live under `reproducers/compatibility` or `--artifacts=DIR`. They include
`original.case`, `minimized.case`, generated calls, each trial's outcomes and state,
worker PHP/extension versions, server/worker logs, `report.json`, and
`reproduce.php`/`reproduce.sh`. Run `bash /path/to/reproduce.sh` to replay on new
private servers, or pass `--replay=/path/to/original.case` to the binary. Reproduction
requires this package and the recorded PHP binaries/extensions. **Case and worker
files are trusted executable data**, like PHP reproduction scripts; never load
an untrusted case. Ini files are copied, and replay paths survive harness moves.
Exit codes are 0 for a match, 2 for a stable difference, 1 for instability/runtime
failure, 78 for invalid startup, 124 for a worker timeout, and 128+signal for a
worker crash. Standalone runs retain artifacts even for matches.

```bash
bin/harness --capture=compatibility,crashes,timeouts,failures \
  --jobs=4 --runs=20 --steps=1000 --seed=42 --run-timeout=180 \
  --php-args='-n -d extension=/absolute/path/redis-6.3.0.so' \
  --php-args2='-n -d extension=/absolute/path/redis-6.4.0RC1.so' \
  -- bin/compatibility --steps={steps} --commands=set,get,hset,hgetall,sadd,smembers
```

The harness launches the coordinator under its own PHP and forwards both worker
startup configurations. Stable differences are captured under `compatibility/`,
with all comparison artifacts. As with other modes, successful work directories
are discarded unless `--keep-work` is set. Use the compatibility runner's own
minimizer; `--reduce`, `--rr` and `--asan` are rejected for this capture mode.
No port pool or `--isolate-ports` is needed.
