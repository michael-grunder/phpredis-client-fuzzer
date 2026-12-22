# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Changed

- A `--seed` from an earlier version now generates a different workload,
  because of the generator fixes below.

- `SADD`, `SREM` and `HDEL` are flagged `write` instead of `read`, so `@read`
  no longer selects them and `--key-read-group` treats them as writes. `COPY`,
  `GEOADD`, `GEORADIUS`, `GEOSEARCHSTORE`, `GETEX`, `PERSIST`, `PFADD`,
  `PFMERGE`, `SDIFFSTORE`, `SETNX`, `SINTERSTORE` and `SUNIONSTORE` are now
  flagged `invalidating`.

- `GETRANGE` and `APPEND` run by default. They were the only commands with the
  `raw` flag, which hid them unless `--raw` or `--raw-chaos` was given.

- `Tester::run()` commits a step only after hooks accept it, and shares one
  definition of command eligibility and one `--catch` matcher with saturation.

- `bin/sapi client` retains isolated requests that log no workload calls
  and continues. Three consecutive empty requests on one port stop the
  client. Empty requests count as failures in finite runs.

- Runs using `--config` now lint the effective YAML configuration, including
  bundled child workloads, before starting a campaign.

- `bin/sapi client` records workload HTTP timeouts, retains partial responses,
  and continues by default. Use `--stop-on-timeout` to exit 124 immediately.

- `bin/repros` rescans the reproducer directory every second, keeping the
  selection and any gdb backtraces, so new captures show up without `r`.

### Fixed

- `bin/diff --allow-flush` without `--commands` now generates flushes.

- Private Redis servers stop when the process that started them is killed or
  crashes, where `setpriv` supports it.

- Every `SETBIT` and `BITPOS` client-method call, and most `XTRIM` and many
  `XAUTOCLAIM` and `BITCOUNT` calls, failed with a `TypeError` before reaching
  Redis because the generators passed the wrong argument types. `XTRIM` now also
  sends a threshold that matches `MINID` or `MAXLEN`, and `LIMIT` only with `~`.

- `--raw` runs of `GETRANGE`, `LRANGE`, `LTRIM` and `HSET` called the client
  method instead of `rawCommand()`. Raw list pushes, `HMSET`, `HSETEX`,
  `HIMPORT`, `LPOS`, `SETEX` and `PSETEX` now send byte strings instead of PHP
  arrays and objects, and raw `BITPOS` sends a valid bit.

- Negative rank ranges for `ZRANGE`, `ZREVRANGE`, `ZREMRANGEBYRANK` and `BITPOS`
  were always inverted and selected at most one element. `HINCRBY`,
  `HINCRBYFLOAT` and `HSTRLEN` now use the typed `ifield:`/`ffield:` members
  instead of `hash:N:`. Random key patterns keep their leading `*`.

- Cache saturation bypassed invocation hooks and guards, and recorded a failing
  lifecycle hook as a client exception instead of aborting the run.

- HTTP requests could replace the server's `commands` filter and lift its time
  limit with `seconds=0`. Requests can now only narrow both.

- `--forks` runs near the 1,024 limit hung forever once descriptors passed
  `FD_SETSIZE`. A stop signal received while forking now stops further forks
  and always reaches the children already started.

- A failure while starting a run no longer leaves the script logger open for
  the next run in the same process, a Relay stats failure no longer hides the
  original error, and every client gets `preDestructor` even if one hook fails.

- The SAPI interruption test now waits for a partial response from any
  concurrent request, since workers can start them in any order.

- Resolve PHPStan type errors in the command invocation callback and the
  `KEYS` random prefix bound.

- `hooks/clamp-read-timeout.php` also caps `OPT_BACKOFF_BASE` and
  `OPT_BACKOFF_CAP` at `FUZZ_MAX_BACKOFF_MS` (default 500 ms). Random values
  near 1e9 ms made the reconnect after another worker's `CLIENT KILL` sleep for
  days, surfacing as harness timeouts.

- Allow random PhpRedis `multi` calls from pipeline mode, making transaction
  queue errors after earlier pipeline replies reachable in stateful workloads.

- Random pipeline testing now detects `pipeline()` support instead of rejecting
  both cluster classes, enabling capable Relay and PhpRedis cluster builds.

- `bin/compatibility` no longer generates methods that only the first client
  has, which made Relay vs PhpRedis runs fail on "undefined method"; the excluded
  names go to `report.json`. `HMGET` replies are now compared in order. When a
  minimization candidate crashes or times out, it no longer aborts the stable
  divergence report, and `reproduce.sh` is written before the first replay.
- Differential and compatibility message comparison also normalizes the method
  name case and arginfo parameter names in engine `Argument #N ($name)` errors.
  Previously Relay-vs-PhpRedis runs diverged on identical `TypeError`s.

### Removed

- The `raw` command flag (`Command::RAW`, `@raw`). `--raw` and `--raw-chaos` are
  unchanged.

- Unused internals: `Commands\Stats`, `Commands\Totals`,
  `Registry::randomCommand()`, `Utilities::panicAbort()`,
  `Utilities::bytesToSize()`, and `FuzzConfig::getHash()`,
  `randomScoreRange()`, `randomLexRange()` and `randomLexArg()`.

### Added

- `bin/diff --peer-chance` tests Relay's cache coherence: read a key, write it
  from another client, and read it again once Relay has received the
  invalidation. Divergences that need Relay's cache are labelled, deduplicated
  separately, and minimized as such.

- `bin/diff --ephemeral` runs against a private `redis-server`, which makes
  `--allow-flush` safe with concurrent runs.

- The dashboard linked by `bin/sapi info --cache` now opens on a live
  overview of server processes, threads, client jobs and request history.
  It works without Relay and with terminal dashboards disabled.

- Support repeatable `--env NAME=VALUE` and YAML `env` lists for
  `bin/harness` and `bin/sapi serve` child processes with or without rr.

- Configure the long-lived SAPI HTTP listener with `serve.host` in YAML or
  `bin/sapi serve --host`. The default remains `127.0.0.1`.

- Add `bin/sapi info --cache` to open the running server's shared Relay cache
  in a browser, including endpoint stats, per-key lease generations, writer
  leases and heap allocations.

- Add `bin/lint-config` to check YAML presets and runner-specific command
  selections offline, individually or in batches.

- `bin/sapi serve` and burst runs accept `--workers=0` to run a single
  PHP process, including with request threads enabled.

- `bin/sapi` and `bin/sapi serve` accept `--php PATH` and `--threads N`
  for instrumented ZTS CLI servers. Soak request journals include the thread
  ID on ZTS builds, and the dashboard tracks overlapping requests per thread.
- `bin/sapi serve` and `bin/sapi client` accept YAML configuration for
  long-lived servers and their workload clients.

- Add repeatable `--rr-env NAME=VALUE` to `bin/harness` and `bin/sapi serve`,
  with `harness.rr-env` in YAML, to set variables in the recorded process.

- `bin/harness --evilresp-upstream HOST:PORT` starts a private cluster proxy
  per run, including reduction trials, and supplies its ready seed as `{port}`.
  CLI and YAML accept the same options.

- `hooks/evilresp.php` accepts `evilresp.shared=1` (in manual or chaos mode) to
  share one proxy across concurrent jobs: it skips `DEBUG EVIL MODE RESET` so
  jobs do not drop each other's connections, permits `evilresp.cluster` without
  a dedicated proxy (for example under `rr`), and rejects conflicting non-zero
  `EVILRESP_RESET` values.

- `hooks/evilresp.php` accepts `evilresp.cluster` (scenario candidates, one
  drawn per run) and `evilresp.cluster_every`, driving evilresp's process-wide
  `DEBUG EVIL CLUSTER SCENARIO` topology simulation once per run after the
  reset. The hook refuses the option when `EVILRESP_RESET=0`.

- Include a fixed unknown-command probe in the default `rawcommand` workload,
  with cluster routing and normal diagnostics/reproduction logging, without
  requiring raw mode or raw chaos.

- Add explicit YAML configuration for harness, tester/coercive, SAPI campaigns,
  compatibility, and differential runs. Reuse CLI option catalogs and safety
  validation, support scalar overrides and repeatable options, and expand
  child settings before target checks and reproduction. Add `symfony/yaml`.

- Document an 80-character line limit for commit messages and a soft target
  for new code in `AGENTS.md`.

- Add opt-in seeded deserialization failure injection during mixed workloads and
  named scenarios for exceptions, engine errors, fatal/compile/user errors, OOM,
  execution timeout, exit, and separately selected same-key recursion. Warm PHP
  or igbinary callback fixtures before failure, preserve concrete script replay,
  require the crash gate, and keep persisted fixtures inert outside armed calls.

- Add `bin/compatibility` for separate-process, same-topology comparisons of all
  four clients, including two versions of the same extension. Own private Redis
  servers per comparison, record concrete seeded workload calls, compare typed
  replies and logical state, check replay stability, remove irrelevant calls,
  and retain both original and minimized reproducers. Add command ordering
  metadata, `harness --capture=compatibility`, and independent second PHP startup
  options (`--php2`, `--php-args2`, `--php-ini2`).

- Add opt-in `lua-replies` scenarios for all four clients: bounded Lua integer,
  binary-string and nested-array replies, followed by successful SHA reuse on
  the same keyed primary, with recorded arguments and reply assertions.

- Add opt-in cluster transaction scenarios for queue-time errors, WATCH aborts,
  and runtime error alignment on two verified primary nodes. Exercise both
  failure positions, client-specific partial commits, and subsequent recovery
  on both connections, with server-free regression tests.

- Add method and raw-protocol handlers for Redis 8.12 set-member expiration
  commands, `SADDEX`, `BITRANGEINTARRAY`, and admin-gated `BLESS`, including
  logged consumption of Relay's lazy `BLESS SCAN` iterator.

- Add opt-in `sapi serve --heal` to replace exited workers through authenticated,
  capped fork requests. Retain worker exit diagnostics and healing replies, track
  replacement descendants for cleanup, and reject `--stop-on-worker-exit` conflicts.

- Add a terminal dashboard for `sapi client`, showing request totals, failures,
  concurrency, seeds and running/recent requests. Use `--no-tui` or redirect
  stdout to retain the existing full-response and request-event output.

- Add `sapi client --continue-on-failure`. Retain failed workloads and continue
  after confirmed normal PHP shutdown; keep startup, transport and shutdown
  failures fatal. Finite runs
  still report failure if any request failed. Restart existing SAPI servers to
  supply completion markers for failed workloads.

- Add `sapi client --jobs=N|MIN-MAX` for continuously refilled concurrent HTTP
  requests or a deterministic ramp between bounds. Preserve workload seeds,
  per-request deadlines and failure evidence; share the total request limit
  across jobs. Explicit jobs bypass idle pauses; the default remains sequential.

- Save full all-thread gdb backtraces beside captured harness, minimized and SAPI
  worker cores. Keep SAPI supervision and harness shutdown responsive while gdb
  runs; retain diagnostics and partial reports on failure or timeout, and never
  overwrite existing reports.

- Add `sapi serve --rr` and `--rr-chaos`, retain recordings in the server's
  `rr-trace` directory, let rr finalise during shutdown, and report trace paths
  and recording failures through exit diagnostics, JSON reports and `sapi info`.
- Collect SAPI worker core dumps by PID into `cores/<pid>/`, preserving original
  files and existing captures. Require `%p` in file core patterns, exclude stale
  dumps and symlinks, and report capture results in the process journal.

- Add a SAPI TUI worker pane between the summary and requests, showing each
  worker and serving parent's PID, state, exit code and terminating signal.

- Show live SAPI workers and parent status; record per-process exit codes,
  signals, raw wait statuses and cleanup phases in `processes.jsonl`. Preserve
  the initiating failure, pre-cleanup counts and stderr tail in `exit.json`, and
  print diagnostics after restoring the terminal. Add `serve --json` events.

- Add SAPI `info [ID]` and `list` commands to show server directories, startup
  settings, logs and client commands without issuing workloads. List live
  supervisors while excluding stale PIDs.

- Publish hashed SAPI server IDs and per-user latest path pointers in the temp
  directory. Allow clients to select `--server=ID` or discover the latest ready
  server without a directory argument; reject stale pointers and unsafe files.

- Add `redis-client-tester-sapi serve` and `client` for long-running PHP worker
  testing, with interactive request statistics, daemon logging, independent
  concurrent clients, normal workload filters/weights, seeded scripts, streamed
  response capture, and retained diagnostics. Authenticate dynamic request paths,
  reject replay, and reuse worker-death detection and process-group shutdown.

- Add an opening flaw-type category page to `redis-client-tester-repros`, with
  capture counts, category filtering, and navigation back from the capture list.

- Add SAPI `--step-jitter=0..100` to vary per-request step budgets deterministically
  without changing workload seeds. Record concrete budgets in scripts and
  `workload.json`, and preserve per-request scales during harness reduction.

- Add `redis-client-tester-sapi` for seeded workloads in concurrent HTTP requests
  against persistent PHP built-in server workers, with idle intervals, bounded
  requests, worker-death detection, process-group cleanup, and per-request scripts
  and responses. Integrate harness startup settings, descendant cores, retained
  SAPI artifacts, rr/ASAN recording, and Valgrind server wrappers.
- Add opt-in `--persistent` / `ClientConfiguration::persistent` for all four
  clients, enabled by the SAPI runner and preserved in call logs and reconnects.

- Add opt-in TLS transport and JSON SSL context options to the fuzzers, harness
  startup probes, coverage, command statistics, and client killer. Support all
  four clients through `TlsConfiguration`, preserve TLS on reconnects and in
  reproducer scripts, and encrypt the differential runner's neutral RESP socket.

- Add `--saturate-mode=churn` (`SaturationMode::Churn`): each saturation step
  seeds a key, then wraps an optional whole-value read in randomly chosen
  partial Relay-cached reads (lengths, member checks, field and range reads), so
  Relay's partial cache entries are created, upgraded to whole values, and hit.
- Add the `phpser` serializer choice (when PhpRedis defines
  `Redis::SERIALIZER_PHPSER`), random `OPT_PACK_IGNORE_NUMBERS` and backoff
  option changes, and `AGGREGATE COUNT` for zset union/intersection commands.
- Add local `conf.d/build-redis.sh` and `conf.d/build-relay.sh` helpers to build
  ASAN-instrumented extensions from working source copies, retain build logs and
  previous modules, and copy successful builds into `conf.d`. PhpRedis enables
  zstd, lz4, msgpack, and igbinary support.
- Add `bin/redis-client-tester-repros`, a read-only TUI (and `--list`/`--show` text mode)
  for browsing harness reproducers, with a per-capture defect headline from the
  parsed sanitizer report, a glibc assertion, or a gdb backtrace of the core,
  and grouping of captures by address-free defect signature.
- Add `--asan` and `--asan-runtime FILE` to `redis-client-tester-harness`, a
  `sanitizers` capture kind (`reproducers/sanitizer/`), and `bin/redis-client-tester-asan`
  for single ASAN runs. Sanitizer reports in stderr are classified regardless of
  exit status, recorded as `sanitizer_message` and `asan_environment` in
  `meta.json`, and required again during step reduction.
- Add `bin/redis-client-tester-diff`, a stateful differential fuzzer that runs
  identical, seeded, explicitly represented testcases through PhpRedis and
  Relay from identical Redis state (seeded and inspected through a separate
  raw RESP connection), compares replies with Redis-semantics-aware
  canonicalization, and compares the resulting per-prefix state. Confirmed
  divergences are self-checked, analysed per operation, minimized, deduplicated
  by signature, and saved as `case.json`, `metadata.json`, and a standalone
  `reproduce.php`. Keys stay under a per-run prefix, flush commands require
  `--allow-flush`, and the binary follows the `redis-client-tester-harness` seed,
  `{steps}`, and exit-code conventions.
- Add the `@common` command flag for 60 curated everyday Redis commands.
- Add `RunConfiguration::commandGroups` for intersections of OR filter groups,
  retaining groups in reports and preserving server-controlled HTTP groups.
- Add opt-in `evilresp.fresh_seed=1` hook argument for a fresh deterministic
  proxy seed on each CHAOS arm attempt, preserving concrete per-node seeds in
  reproduction scripts and keeping the default one-seed-per-run behavior.
- Add `--pick-client` to the fuzzer CLI to select matching clients from mixed
  standalone/cluster lists using the target port's topology, while preserving
  counts and deliberate single-topology mismatches.
- Add opt-in `cache-hll` and `cache-collections` scenarios for F01/F02: bounded
  HLL and collection warming/mutation fixtures, server count parity, Relay cache
  counter observations, and server-free regression tests.
- Add a source-backed Relay coverage opportunity report with prioritized test
  scenarios and a plan for measuring incremental coverage.
- add a changelog

### Changed

- Clarify repository boundaries in the agent guide and remove unrelated preset
  changes from the package changelog.

- Keep README examples and release notes focused on distributed package features.

- Hide exited or missing workers from the server TUI after five seconds, with or
  without healing. Preserve their PIDs, exit codes and signals in the process
  journal and final report.

- Clean successful SAPI request scripts, concrete call logs, HTTP captures and
  replay markers by default, and remove successful standalone burst directories.
  Add `--keep-work` to retain successes; preserve failed/incomplete requests and
  harness-owned evidence. Compact consumed request journals at 1 MiB while
  preserving failed events separately. Document retention across all run modes
  and verify uncaptured harness rr runs are removed.

- Rename `bin/redis-client-tester` to `bin/tester` and drop the
  `redis-client-tester-` prefix from companion binaries. Update Composer entries,
  CLI output, process discovery, documentation, and tests.

- Keep long-running SAPI supervisors alive after worker exits by default; add
  `serve --stop-on-worker-exit` to opt into stopping the remaining pool. Parent
  exits still stop the supervisor. End shutdown output with a guide to retained
  diagnostic files, also on stderr in JSON mode.

- Compact the SAPI TUI header to metrics and a selectable 12-character server
  tag. Accept short tags wherever a server ID is used; retain full-ID compatibility.

- Use harness-style php-tui panels and tables for the long-lived SAPI server,
  with aligned summary metrics, running requests, newest-first completed history,
  coloured results and terminal-sized layout.

- Rename the Composer package to `mgrunder/redis-client-tester`, the namespace
  to `Mgrunder\RedisClientTester`, and every binary to the `redis-client-tester`
  prefix. Rename `Fuzzer`, `FuzzResult`, `FuzzerEndpoint`, and
  `FuzzKillerApplication` to `Tester`, `TestResult`, `TesterEndpoint`, and
  `ClientKillerApplication`; update hooks, tests, documentation, generated script
  identifiers. This is a breaking rename without aliases; retain existing
  diagnostic artifacts and the differential generator's seed salt.

- Build Relay and PhpRedis concurrently in `conf.d/build-extensions.sh`, waiting
  for both builds and succeeding only when both succeed.

- Repeated `--commands` arguments now intersect in the strict/coercive fuzzer
  and command catalog CLI. Comma-separated positives still use OR, exclusions
  still remove matches, and all safety gates remain in force.
- Group new harness reproducers under `crash/`, `memory/`, `leak/`, `timeout/`,
  or `failure/` in the output directory, retaining existing captures and the
  separate `failed/` directory for incomplete recordings.

### Fixed

- Select initial and fuzzed codecs using the target client's constants instead
  of limiting Relay to PhpRedis's compiled features. Automatic choices share
  support across mixed clients and check Relay's runtime codec availability.
  Log codec arguments without referencing undefined optional PhpRedis constants.
  Keep the no-msgpack hook effective when only Relay declares that serializer.

- Accept the cluster `[false]` EXEC reply in the existing WATCH-abort scenario.

- Ignore empty `/proc` status reads during SAPI worker reaping so successful
  shutdowns do not become false timeouts. Only label a reduction as minimized
  when its final replay confirms the same failure; retain unconfirmed evidence.
  Distinguish child-reported timeouts from an expired harness deadline in metadata.

- Restore the harness's original terminal settings by avoiding a second TUI
  initialization; emit a terminal reset on exit and clean up on PHP shutdown.

- Authenticate SAPI requests before returning their run token, and scan server
  diagnostics without loading the entire log into memory.

- Cancel harness capture, rr trace waits, and reduction on shutdown and kill
  owned inferiors and SAPI workers after the first stop request. Preserve
  existing captures and interrupted work artifacts without requiring `--keep-work`.

- Keep the harness dashboard refreshing and accepting quit keys during step
  reduction, the final minimized replay, rr trace finalization, and process
  termination waits, including detached SAPI worker cleanup.

- Kill owned harness process groups and detached SAPI workers on forced exit,
  including reduction runs and shutdown after errors. Clean up descendants after
  ordinary runs and find orphan workers even if their parent died before discovery.

- Fix PHPStan errors in command dispatch, differential helpers, value corpus
  generation, and the evilresp test's mutable command snapshots without changing
  seeded workloads or suppressing diagnostics.

- Flag `BITPOS`, `PFCOUNT`, `ZCOUNT`, `ZMSCORE`, `ZRANK`, `ZREVRANK`, and
  `ZSCORE` as `cached`; Relay serves all of them from its in-memory cache, but
  `@cached` filters skipped them.
- Reconnect standalone `Relay\Relay` clients after `close`/`pclose`; previously
  every later step of the run threw "Not connected".
- Never send local client helpers through raw chaos, which only produced
  "unknown command" errors.
- Accept Relay 0.60's nullable `connect()` context in the test fixture.
- Fail harness startup before spawning jobs when a `{port}` pool endpoint
  cannot connect or answer PING, listing each failed host/port and its error.
- Reject unknown command flags even when an earlier OR pattern matched or a
  previous filter group selected no commands.
- `hooks/evilresp.php` no longer aborts the whole run with "preCommand hook
  evilresp failed: Must be connected to get mode" when a Relay client was
  closed by a `close`/`pclose` step or the `disconnect-recovery` scenario; a
  client that cannot report its mode is skipped until it reconnects.
- The `disconnect-recovery` scenario records the standalone endpoint and
  timeouts before `close()` (Relay's `getHost()`/`getPort()` throw afterwards),
  reconnects with the same connect timeout and restores `OPT_READ_TIMEOUT`
  (a bare `connect()` leaves both clients with unlimited timeouts, which hung
  a run inside Relay's `recv()` through evilresp), and judges the
  `close-restores-atomic-mode` postcondition only after reconnecting, so a
  Relay client that fails that postcondition is no longer left disconnected
  for every later scenario and fuzz step in the run.
- `--output=json` no longer fails with "Malformed UTF-8 characters" (exit 1)
  when a generated value or reply contains invalid UTF-8; such bytes are now
  substituted so differential observations stay readable.

- Clarify worker PHP selection for coverage builds.
