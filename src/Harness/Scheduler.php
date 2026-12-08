<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Harness;

use Mgrunder\RedisClientTester\Cli\ExitCode;

/**
 * The campaign loop: keeps `--jobs` fuzzer runs in flight, reaps and classifies
 * each one, captures and (optionally) minimises failures, and stops on the
 * configured limits or an operator quit.
 */
final class Scheduler
{
    /** @var list<Job> */
    private array $active = [];

    /** @var list<Job> newest first */
    private array $recent = [];

    /** @var array<int, true> occupied display slots */
    private array $slots = [];

    private bool $stopping = false;

    /**
     * The first run that exited with ExitCode::STARTUP, if any. Its presence
     * ends the campaign: the fuzzer rejected the command line, so no run can
     * do any work.
     */
    private ?Job $startupFailure = null;

    /** microtime of the most recent operator interrupt while already stopping. */
    private float $lastInterruptAt = 0.0;

    /**
     * Seconds within which a second interrupt (right after entering shutdown, or
     * a quick double-tap after a reminder) escalates to an immediate exit.
     */
    private const INTERRUPT_WINDOW = 2.0;

    private ?int $seedCursor;

    private readonly RrAbortLog $rrAbortLog;

    /** True once the "rr is aborting on most runs" warning has been shown. */
    private bool $rrAbortWarned = false;

    /**
     * How many runs rr has to abort on before the rate is worth a warning.
     * Below this a bad rate is just a small sample.
     */
    private const RR_ABORT_WARN_AT = 5;

    public function __construct(
        private readonly HarnessOptions $options,
        private readonly string $outputDir,
        private readonly JobRunner $runner,
        private readonly Reducer $reducer,
        private readonly ReproStore $store,
        private readonly PortPool $ports,
        private readonly Stats $stats,
        private readonly View $view,
        private readonly string $phpVersion,
    ) {
        $this->seedCursor = $options->seed;
        $this->rrAbortLog = RrAbortLog::inDirectory($outputDir);
    }

    public function run(): int
    {
        $this->installSignalHandlers();
        $this->view->start();

        try {
            $this->runner->setHeartbeat($this->heartbeat(...));
            while (true) {
                $this->heartbeat();

                $this->reap();
                if (!$this->stopping) {
                    $this->fill();
                }
                $this->view->render($this->stats, $this->snapshot());

                if (!$this->stopping && $this->campaignComplete()) {
                    if ($this->active === []) {
                        break;
                    }
                    $this->stopping = true;
                }

                usleep(50_000);
            }

            $this->view->render($this->stats, $this->snapshot());
        } catch (ShutdownRequested) {
            $this->runner->cleanup();
            $this->active = [];
            $this->view->render($this->stats, $this->snapshot());
        } catch (\Throwable $error) {
            $this->stopping = true; // Retain logs for the failed infrastructure.
            throw $error;
        } finally {
            $this->runner->setHeartbeat(null);
            $this->view->stop();
        }

        $this->summary();

        if ($this->startupFailure !== null) {
            return ExitCode::STARTUP;
        }

        return $this->stats->reproducers > 0 ? ExitCode::FAILURE : ExitCode::SUCCESS;
    }

    /** Whether shutdown abandoned work whose partial artifacts must be retained. */
    public function isStopping(): bool
    {
        return $this->stopping;
    }

    private function heartbeat(): void
    {
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
        if ($this->view->quitRequested()) {
            $this->requestStop();
        }
        $this->view->render($this->stats, $this->snapshot());
        if ($this->stopping) {
            throw new ShutdownRequested();
        }
    }

    /**
     * Handle an operator stop request (Ctrl+C, or q/Esc in the TUI). The first
     * request cancels capture and reduction at the next heartbeat and kills
     * owned inferiors. A further request while shutdown is already under way —
     * immediately, or a quick double-tap once the reminder has been shown —
     * forces an immediate exit after killing owned process groups. A lone
     * request after the window has lapsed only re-arms it and prints a hint, so
     * an operator can tell "still stopping a slow run" from "wedged".
     */
    private function requestStop(): void
    {
        $now = microtime(true);

        if (!$this->stopping) {
            $this->stopping = true;
            $this->lastInterruptAt = $now;
            $this->view->note('stopping — cancelling capture and reduction, killing inferiors; interrupt again to exit now');
            return;
        }

        if ($now - $this->lastInterruptAt <= self::INTERRUPT_WINDOW) {
            $this->forceQuit();
        }

        $this->lastInterruptAt = $now;
        $this->view->note('still shutting down — interrupt twice quickly to exit immediately');
    }

    /**
     * Abandon pending processing, kill owned runs and detached SAPI workers,
     * restore the terminal, and exit without waiting for diagnostics.
     */
    private function forceQuit(): never
    {
        // Further interrupts must not interrupt the cleanup itself.
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGINT, SIG_IGN);
            pcntl_signal(SIGTERM, SIG_IGN);
        }
        $this->runner->cleanup();
        $this->view->stop();
        fwrite(STDOUT, "\nharness: forced exit on operator interrupt — killed owned runs and SAPI workers\n");
        exit(130);
    }

    private function reap(): void
    {
        $survivors = [];
        foreach ($this->active as $job) {
            $this->heartbeat();
            $this->runner->poll($job);
            if ($job->isRunning()) {
                $survivors[] = $job;
                continue;
            }

            $this->finish($job);
        }

        $this->active = $survivors;
    }

    /**
     * Account for a run that completed before shutdown cancelled processing.
     */
    private function finish(Job $job): void
    {
        $this->stats->completed++;
        if ($job->failure) {
            $this->stats->failures++;
        }
        match ($job->status) {
            JobStatus::Passed => $this->stats->passed++,
            JobStatus::Skipped => $this->stats->skipped++,
            JobStatus::Failed, JobStatus::Crashed, JobStatus::TimedOut, JobStatus::Leaked, JobStatus::MemoryFailed, JobStatus::SanitizerFailed
                => $this->onCapture($job),
            JobStatus::CaptureFailed => $this->onCaptureFailure($job),
            JobStatus::RrAborted => $this->onRrAbort($job),
            JobStatus::StartupFailed => $this->onStartupFailure($job),
            JobStatus::Running => null,
        };

        if ($job->port !== null) {
            $this->ports->release($job->port);
        }
        unset($this->slots[$job->slot]);
        $this->pushRecent($job);
        $this->view->note($this->describe($job));
    }

    /**
     * A run that never started: the fuzzer rejected its command line. Repeating
     * it can only produce the same rejection, so stop spawning and remember the
     * child's diagnostic for the summary.
     */
    private function onStartupFailure(Job $job): void
    {
        $this->stats->startupFailures++;

        if ($this->startupFailure === null) {
            $this->startupFailure = $job;
            $this->view->note('STARTUP FAILURE — the fuzzer rejected its command line; stopping');
        }

        $this->stopping = true;
    }

    /**
     * A failure whose artifacts cannot be replayed. It is parked under
     * `failed/`, counted on its own, and deliberately kept out of the
     * reproducer count: it must not satisfy `--reproducers N`, must not be fed
     * to the reducer (whose whole method is re-running it), and must not turn
     * a campaign that found nothing into a failing exit code.
     */
    private function onCaptureFailure(Job $job): void
    {
        $this->stats->failedReproducers++;

        if ($this->stats->failedReproducers === 1) {
            $this->view->note(sprintf(
                'trace capture failed (%s) — parked under %s/%s, not counted as a reproducer',
                $job->traceFailure ?? 'unusable artifacts',
                $this->outputDir,
                ReproStore::FAILED,
            ));
        }
    }

    /**
     * A run rr aborted on. The recorder failed, not the client, so there is
     * nothing to capture and nothing to reduce — but a campaign where this
     * keeps happening is not fuzzing anything, so every one is logged and the
     * rate is watched.
     */
    private function onRrAbort(Job $job): void
    {
        $this->stats->rrAborts++;
        $this->rrAbortLog->append(
            $this->store->pid(),
            $job,
            $job->rrFatal ?? 'rr aborted without a diagnostic',
            $this->options->keepWork ? $job->workDir : null,
        );

        if ($this->stats->rrAborts === 1) {
            $this->view->note(sprintf(
                'rr aborted while recording (%s) — run discarded, not captured; logged in %s/%s',
                $job->rrFatal ?? 'no diagnostic',
                $this->outputDir,
                RrAbortLog::FILE,
            ));
        }

        $this->warnOnRrAbortRate();
    }

    /**
     * Losing the odd run to rr is normal. Losing most of them means the runs
     * are never reaching the client at all — a machine problem, or another
     * harness writing into the same output directory — and that is worth
     * saying once, while the campaign is still running.
     */
    private function warnOnRrAbortRate(): void
    {
        if ($this->rrAbortWarned || $this->stats->rrAborts < self::RR_ABORT_WARN_AT) {
            return;
        }
        if ($this->stats->rrAborts * 2 < $this->stats->completed) {
            return;
        }

        $this->rrAbortWarned = true;
        $this->view->note(sprintf(
            'rr aborted on %d of %d completed run(s) — these are recorder failures, not client failures;'
            . ' check that no other harness is writing to %s',
            $this->stats->rrAborts,
            $this->stats->completed,
            $this->outputDir,
        ));
    }

    private function onCapture(Job $job): void
    {
        if ($job->status === JobStatus::Crashed) {
            $this->stats->crashes++;
        }
        if ($job->status === JobStatus::TimedOut) {
            $this->stats->timeouts++;
        }
        if ($job->status === JobStatus::Leaked) {
            $this->stats->leaks++;
        }
        if ($job->status === JobStatus::MemoryFailed) {
            $this->stats->memory++;
        }
        if ($job->status === JobStatus::SanitizerFailed) {
            $this->stats->sanitizers++;
        }
        $this->stats->reproducers++;

        if ($this->options->reduce !== 'steps' || $job->reproDir === null || $job->steps <= 1) {
            return;
        }

        $original = $job->note;
        $job->note = 'reducing…';
        $this->heartbeat();

        $result = $this->reducer->reduce($job);
        if ($result === null) {
            $job->note = $original !== '' ? $original : 'not reducible';
            return;
        }

        $job->note = 'recording minimum…';
        $this->heartbeat();
        $finalTimeout = max(10.0, $job->duration() * 4.0);
        $final = $this->runner->rerun(
            $job->seed,
            $job->port,
            $result['steps'],
            $finalTimeout,
            $this->options->rr,
        );
        $this->heartbeat();
        if (!$result['outcome']->verdict->matches($final->verdict)) {
            $job->note = $original . ' — reduction unconfirmed';
            $this->view->note('Final reduction replay did not reproduce; retained trial and replay artifacts in '
                . $result['outcome']->workDir . ' and ' . $final->workDir);
            return;
        }
        $this->store->addMinimized($job->reproDir, $final, $result['steps']);
        $job->reducedSteps = $result['steps'];
        $this->runner->cleanupOutcome($final);
        $this->runner->cleanupOutcome($result['outcome']);
        $this->stats->reductions++;
        $job->note = sprintf('%s min %d/%d', $original !== '' ? $original : 'repro', $result['steps'], $job->steps);
    }

    private function fill(): void
    {
        while (count($this->active) < $this->options->jobs && $this->canStart()) {
            $port = null;
            if (!$this->ports->isEmpty()) {
                $port = $this->ports->acquire();
                if ($port === null) {
                    return; // every isolated port is busy right now
                }
            }

            $slot = $this->takeSlot();
            $seed = $this->nextSeed();

            try {
                $job = $this->runner->spawn($slot, $port, $seed);
            } catch (\Throwable $exception) {
                if ($port !== null) {
                    $this->ports->release($port);
                }
                unset($this->slots[$slot]);
                throw $exception;
            }

            $this->active[] = $job;
            $this->stats->started++;
        }
    }

    private function canStart(): bool
    {
        if ($this->stopping) {
            return false;
        }
        if ($this->options->maxRuns > 0 && $this->stats->started >= $this->options->maxRuns) {
            return false;
        }
        if ($this->options->maxSeconds > 0.0 && $this->stats->elapsed() >= $this->options->maxSeconds) {
            return false;
        }
        if ($this->options->maxReproducers > 0 && $this->stats->reproducers >= $this->options->maxReproducers) {
            return false;
        }

        return true;
    }

    private function campaignComplete(): bool
    {
        if ($this->options->maxReproducers > 0 && $this->stats->reproducers >= $this->options->maxReproducers) {
            return true;
        }
        if ($this->active !== [] || $this->canStart()) {
            return false;
        }

        // Nothing running and canStart() is false: a limit has been reached.
        return $this->options->maxRuns > 0 || $this->options->maxSeconds > 0.0;
    }

    private function takeSlot(): int
    {
        for ($slot = 0; $slot < $this->options->jobs; $slot++) {
            if (!isset($this->slots[$slot])) {
                $this->slots[$slot] = true;
                return $slot;
            }
        }

        $this->slots[$this->options->jobs] = true;
        return $this->options->jobs;
    }

    private function nextSeed(): int
    {
        if ($this->seedCursor === null) {
            return random_int(0, PHP_INT_MAX);
        }

        return $this->seedCursor++;
    }

    private function pushRecent(Job $job): void
    {
        array_unshift($this->recent, $job);
        $this->recent = array_slice($this->recent, 0, 40);
    }

    private function snapshot(): DashboardState
    {
        return new DashboardState(
            jobs: $this->options->jobs,
            steps: $this->options->steps,
            ports: $this->ports->all(),
            rr: $this->options->rr,
            rrChaos: $this->options->rrChaos,
            capture: $this->options->capture,
            reduce: $this->options->reduce,
            output: $this->outputDir,
            phpVersion: $this->phpVersion,
            active: $this->active,
            recent: array_slice($this->recent, 0, 15),
            maxRuns: $this->options->maxRuns > 0 ? $this->options->maxRuns : null,
            maxReproducers: $this->options->maxReproducers > 0 ? $this->options->maxReproducers : null,
            maxSeconds: $this->options->maxSeconds > 0.0 ? $this->options->maxSeconds : null,
            shutdown: $this->shutdownBanner(),
        );
    }

    /** A header line shown while shutdown is stopping owned inferiors. */
    private function shutdownBanner(): ?string
    {
        if (!$this->stopping) {
            return null;
        }

        $armed = microtime(true) - $this->lastInterruptAt <= self::INTERRUPT_WINDOW;
        $hint = $armed ? 'press again to exit now' : 'press twice quickly to exit now';
        $running = count($this->active);

        return $running > 0
            ? sprintf('shutting down — stopping %d run(s) · %s', $running, $hint)
            : 'shutting down · ' . $hint;
    }

    private function describe(Job $job): string
    {
        $head = sprintf(
            'run %d (seed %d%s, %.1fs) ',
            $job->id,
            $job->seed,
            $job->port !== null ? ', port ' . $job->port : '',
            $job->duration(),
        );
        $repro = $job->reproDir !== null
            ? ' -> ' . basename(dirname($job->reproDir)) . '/' . basename($job->reproDir)
            : '';
        $min = $job->reducedSteps !== null ? sprintf(' (min %d steps)', $job->reducedSteps) : '';

        return match ($job->status) {
            JobStatus::Passed => $head . 'ok',
            JobStatus::Skipped => $head . ($job->note !== '' ? $job->note : 'skipped'),
            JobStatus::Crashed => $head . 'CRASH ' . FailureClassifier::signalLabel($job->signal) . $repro . $min,
            JobStatus::SanitizerFailed => $head . 'SANITIZER' . $repro . $min,
            JobStatus::MemoryFailed => $head . 'MEMORY' . $repro . $min,
            JobStatus::Failed => $head . 'FAIL exit ' . ($job->exitCode ?? '?') . $repro . $min,
            JobStatus::TimedOut => $head . 'TIMEOUT'
                . ($job->killSignal === 9 ? ' (SIGKILL)' : '') . $repro . $min,
            JobStatus::Leaked => $head . 'LEAK '
                . ($job->leak !== null
                    ? $job->leak->count . ' (' . $job->leak->bytes . ' bytes, ' . $job->leak->source . ')'
                    : '')
                . $repro . $min,
            JobStatus::CaptureFailed => $head . 'CAPTURE FAILED ' . ($job->note !== '' ? $job->note : '') . $repro,
            JobStatus::RrAborted => $head . 'RR ABORTED ' . ($job->rrFatal ?? ''),
            JobStatus::StartupFailed => $head . 'STARTUP FAILURE exit ' . ($job->exitCode ?? '?'),
            JobStatus::Running => $head . 'running',
        };
    }

    private function summary(): void
    {
        $lines = [
            '',
            sprintf(
                'harness: %d runs, %d failures, %d crashes, %d timeouts, %d leaks, %d memory, %d sanitizers, %d reproducers, %d reduced in %s',
                $this->stats->completed,
                $this->stats->failures,
                $this->stats->crashes,
                $this->stats->timeouts,
                $this->stats->leaks,
                $this->stats->memory,
                $this->stats->sanitizers,
                $this->stats->reproducers,
                $this->stats->reductions,
                $this->stats->formatElapsed(),
            ),
        ];
        if ($this->stats->reproducers > 0) {
            $lines[] = 'harness: reproducers saved under ' . $this->outputDir;
        }
        if ($this->stopping) {
            $lines[] = 'harness: shutdown cancelled further capture and reduction; partial artifacts retained under '
                . $this->outputDir . '/.work/' . $this->store->pid();
        }
        if ($this->stats->failedReproducers > 0) {
            $lines[] = sprintf(
                'harness: %d failed reproducer(s) — artifacts were not replayable (see %s/%s)',
                $this->stats->failedReproducers,
                $this->outputDir,
                ReproStore::FAILED,
            );
        }
        if ($this->stats->rrAborts > 0) {
            $lines[] = sprintf(
                'harness: %d run(s) discarded — rr aborted while recording them, so they say nothing'
                . ' about the client (logged in %s/%s)',
                $this->stats->rrAborts,
                $this->outputDir,
                RrAbortLog::FILE,
            );
        }
        foreach ($this->startupReport() as $line) {
            $lines[] = $line;
        }

        fwrite(STDOUT, implode("\n", $lines) . "\n");
    }

    /**
     * The closing report for a campaign that was stopped because the fuzzer
     * rejected its command line: what the child said, and the exact command it
     * said it about.
     *
     * @return list<string>
     */
    private function startupReport(): array
    {
        $job = $this->startupFailure;
        if ($job === null) {
            return [];
        }

        $lines = [
            '',
            sprintf(
                'harness: stopped — the fuzzer exited %d (startup failure) without running any commands.',
                ExitCode::STARTUP,
            ),
            '',
            'harness: the fuzzer reported:',
        ];
        foreach (explode("\n", $job->startupError ?? '(no output)') as $line) {
            $lines[] = '    ' . $line;
        }
        $lines[] = '';
        $lines[] = 'harness: the command it was given was:';
        $lines[] = '    ' . ReproStore::formatCommand($job->argv);

        return $lines;
    }

    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);
        $handler = function (): void {
            $this->requestStop();
        };

        if (defined('SIGINT')) {
            pcntl_signal(SIGINT, $handler);
        }
        if (defined('SIGTERM')) {
            pcntl_signal(SIGTERM, $handler);
        }
    }
}
