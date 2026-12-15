<?php

declare(strict_types=1);

namespace Mgrunder\RedisClientTester\Sapi;

use PhpTui\Term\Actions;
use PhpTui\Term\Terminal;
use PhpTui\Tui\Bridge\PhpTerm\PhpTermBackend;
use PhpTui\Tui\Display\Display;
use PhpTui\Tui\DisplayBuilder;
use PhpTui\Tui\Extension\Core\Widget\BlockWidget;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\TableWidget;
use PhpTui\Tui\Extension\Core\Widget\Table\TableCell;
use PhpTui\Tui\Extension\Core\Widget\Table\TableRow;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Title;
use PhpTui\Tui\Widget\Borders;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\Widget;

/**
 * Tail the server's request journal without retaining the full history in memory.
 * @phpstan-import-type PoolState from Server
 * @phpstan-import-type ProcessState from Server
 * @phpstan-type RequestRow array{path: string, pid: int, tid: int, elapsed: float, exit: ?int, http: ?int, status: string, colour: string}
 */
final class SoakMonitor
{
    private ?Terminal $terminal = null;
    private ?Display $display = null;
    /** @var resource */
    private $events;
    /** @var list<RequestRow> */
    private array $recent = [];
    /** @var array<int, array{pid: int, path: string, started: float}> */
    private array $active = [];
    private int $started = 0;
    private int $completed = 0;
    private float $lastRender = 0;
    private float $lastSummary = 0;
    private readonly float $since;
    /** @var PoolState|null */
    private ?array $pool = null;

    public function __construct(private readonly string $directory, private readonly int $history, bool $tui, private readonly bool $json = false, private readonly bool $keepWork = false)
    {
        $events = fopen($directory . '/requests.jsonl', 'x+');
        if ($events === false) {
            throw new \RuntimeException('cannot create request journal');
        }
        $this->events = $events;
        $this->since = microtime(true);
        if ($tui) {
            $this->terminal = Terminal::new();
            $this->display = DisplayBuilder::default(PhpTermBackend::new($this->terminal))->fullscreen()->build();
            $this->terminal->execute(Actions::alternateScreenEnable(), Actions::cursorHide());
        }
    }

    /** @param PoolState|null $pool */
    public function render(string $serverId, bool $force = false, ?array $pool = null): void
    {
        $this->pool = $pool;
        fseek($this->events, 0, SEEK_CUR); // Clear EOF after another process appends.
        // Limit work per tick so a busy journal cannot starve worker supervision.
        for ($index = 0; $index < 1000; $index++) {
            $offset = ftell($this->events);
            $line = fgets($this->events, 65536);
            if ($line === false) {
                break;
            }
            if (!str_ends_with($line, "\n")) {
                if ($offset !== false) {
                    fseek($this->events, $offset);
                }
                break;
            }
            $event = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($event) || !is_string($event['path'] ?? null) || !is_int($event['pid'] ?? null)
                || (!is_float($event['started'] ?? null) && !is_int($event['started'] ?? null))
                || !in_array($event['event'] ?? null, ['start', 'finish'], true)) {
                throw new \RuntimeException('invalid request journal');
            }
            $tid = is_int($event['tid'] ?? null) ? $event['tid'] : $event['pid'];
            if ($event['event'] === 'start') {
                $this->started++;
                $this->active[$tid] = ['pid' => $event['pid'], 'path' => $event['path'], 'started' => (float) $event['started']];
            } else {
                $this->completed++;
                unset($this->active[$tid]);
            }
            $summary = sprintf('%s pid=%d %s', $event['event'] === 'start' ? 'START' : 'END', $event['pid'], $event['path']);
            if ($event['event'] === 'finish') {
                $summary .= ' exit=' . json_encode($event['exit'] ?? null) . ' seconds=' . json_encode($event['elapsed'] ?? null);
            }
            if ($event['event'] === 'finish') {
                $exit = $event['exit'] ?? null;
                if ((!is_float($event['elapsed'] ?? null) && !is_int($event['elapsed'] ?? null))
                    || !is_int($event['status'] ?? null)
                    || ($exit !== null && !is_int($exit))) {
                    throw new \RuntimeException('invalid request completion');
                }
                $this->recent[] = $this->row($event['path'], $event['pid'], $tid, (float) $event['elapsed'],
                    $exit, $event['status']);
                $this->recent = array_slice($this->recent, -$this->history);
                if ($exit !== 0 || $event['status'] !== 200
                    || in_array($event['error_type'] ?? null, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
                    if (file_put_contents($this->directory . '/request-failures.jsonl', $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
                        throw new \RuntimeException('cannot preserve failed request event');
                    }
                }
            }
            if ($this->json) {
                echo json_encode(['type' => 'request'] + $event, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            } elseif ($this->display === null) {
                echo $summary . "\n";
            }
        }
        $this->compactJournal();
        $now = microtime(true);
        if (!$force && $now - $this->lastRender < 1) {
            return;
        }
        $this->lastRender = $now;
        $status = ['server' => $serverId, 'elapsed' => $now - $this->since,
            'requests' => $this->started, 'completed' => $this->completed];
        $processes = [];
        foreach ($pool['processes'] ?? [] as $process) {
            if ($process['role'] === 'parent' || $process['state'] === 'running'
                || $now - $process['observed_at'] < 5) {
                $processes[] = $process;
            }
        }
        $rows = [];
        foreach ($this->active as $tid => $request) {
            $rows[] = $this->row($request['path'], $request['pid'], $tid,
                max(0, $now - $request['started']), null, null);
        }
        $rows = [...$rows, ...array_reverse($this->recent)];
        RelayCacheInspector::publish($this->directory . '/overview.json', $status + [
            'sampled' => $now, 'supervisor' => getmypid(), 'history' => $this->history,
            'pool' => ['processes' => $processes] + ($pool ?? []), 'rows' => $rows,
        ]);
        if ($this->json) {
            echo json_encode(['type' => 'status'] + $status + ['pool' => $pool],
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        } elseif ($this->display !== null) {
            $this->display->draw($this->build($serverId, $now, $processes, $rows));
        } elseif ($force || $now - $this->lastSummary >= 10) {
            $this->lastSummary = $now;
            $summary = sprintf('SAPI uptime=%ds requests=%d completed=%d in-flight=%d', (int) ($now - $this->since),
                $this->started, $this->completed, $this->started - $this->completed);
            if ($this->pool !== null) {
                $summary .= sprintf(' workers=%d/%d parent=%s', $this->pool['workers_alive'], $this->pool['workers_expected'],
                    $this->pool['parent_alive'] ? 'up' : 'down');
            }
            echo $summary . "\n";
        }
    }

    private function compactJournal(): void
    {
        $offset = ftell($this->events);
        if ($this->keepWork || $offset === false || $offset < 1048576
            || !flock($this->events, LOCK_EX | LOCK_NB)) {
            return;
        }
        try {
            // Writers append under the same lock: never drop an unread or partial event.
            $stat = fstat($this->events);
            if ($stat !== false && $stat['size'] === $offset) {
                if (!ftruncate($this->events, 0) || !rewind($this->events)) {
                    throw new \RuntimeException('cannot compact consumed request journal');
                }
            }
        } finally {
            flock($this->events, LOCK_UN);
        }
    }

    /**
     * @param list<ProcessState> $processes
     * @param list<RequestRow> $rows
     */
    private function build(string $serverId, float $now, array $processes, array $rows): Widget
    {
        $elapsed = max(0, (int) ($now - $this->since));
        $metrics = TableWidget::default()
            ->widths(Constraint::length(12), Constraint::percentage(50), Constraint::length(12), Constraint::percentage(50))
            ->rows(
                TableRow::fromStrings('Uptime', sprintf('%dd %02d:%02d:%02d', intdiv($elapsed, 86400),
                    intdiv($elapsed % 86400, 3600), intdiv($elapsed % 3600, 60), $elapsed % 60),
                    'Requests', number_format($this->started)),
                TableRow::fromStrings('Completed', number_format($this->completed),
                    'In flight', number_format($this->started - $this->completed)),
                TableRow::fromStrings('Requests/s', sprintf('%.1f', $this->completed / max(1, $now - $this->since)),
                    'History', (string) $this->history),
                TableRow::fromStrings('Workers', $this->pool === null ? '-'
                    : $this->pool['workers_alive'] . '/' . $this->pool['workers_expected'],
                    'Parent', $this->pool === null ? '-' : ($this->pool['parent_alive'] ? 'up' : 'down')),
            );
        $header = BlockWidget::default()
            ->borders(Borders::ALL)
            ->titles(Title::fromString(' sapi — ' . $serverId . ' '))
            ->widget($metrics);

        $workers = [];
        foreach ($processes as $process) {
            $workers[] = TableRow::fromStrings((string) $process['pid'], ucfirst($process['role']),
                ucfirst($process['state']),
                $process['exit_code'] === null ? '-' : (string) $process['exit_code'],
                $process['signal'] === null ? '-' : (string) $process['signal']);
        }
        $workerTable = TableWidget::default()
            ->header(TableRow::fromStrings('PID', 'Role', 'State', 'Exit', 'Signal'))
            ->widths(Constraint::length(8), Constraint::length(8), Constraint::length(8),
                Constraint::length(6), Constraint::min(6))
            ->rows(...$workers);
        $workerTable->columnSpacing = 2;

        $table = TableWidget::default()
            ->header(TableRow::fromStrings('Status', 'PID', 'Time', 'Exit', 'HTTP', 'Request'))
            ->widths(Constraint::length(7), Constraint::length(8), Constraint::length(9),
                Constraint::length(4), Constraint::length(4), Constraint::min(10))
            ->rows(...array_map($this->tableRow(...), $rows));
        $table->columnSpacing = 2;

        return GridWidget::default()
            ->direction(Direction::Vertical)
            ->constraints(Constraint::length(6), Constraint::max(count($workers) + 3), Constraint::min(6))
            ->widgets($header, BlockWidget::default()
                ->borders(Borders::ALL)
                ->titles(Title::fromString(' workers — exit/signal: - = unavailable or not applicable '))
                ->widget($workerTable), BlockWidget::default()
                ->borders(Borders::ALL)
                ->titles(Title::fromString(' requests — running, then newest completed — Ctrl+C to stop '))
                ->widget($table));
    }

    /** @return RequestRow */
    private function row(string $path, int $pid, int $tid, float $elapsed, ?int $exit, ?int $http): array
    {
        [$status, $colour] = match (true) {
            $http === null => ['RUN', 'cyan'],
            $exit === 0 && $http === 200 => ['OK', 'green'],
            $exit === 78 => ['STARTUP', 'yellow'],
            default => ['FAIL', 'red'],
        };
        return compact('path', 'pid', 'tid', 'elapsed', 'exit', 'http', 'status', 'colour');
    }

    /** @param RequestRow $row */
    private function tableRow(array $row): TableRow
    {
        return TableRow::fromCells(
            TableCell::fromLine(Line::parse("<fg={$row['colour']}>{$row['status']}</>")),
            TableCell::fromString((string) $row['pid']),
            TableCell::fromString(sprintf('%.3fs', $row['elapsed'])),
            TableCell::fromString($row['exit'] === null ? '-' : (string) $row['exit']),
            TableCell::fromString($row['http'] === null ? '-' : (string) $row['http']),
            TableCell::fromString(ltrim($row['path'], '/')),
        );
    }

    public function stop(): void
    {
        $this->terminal?->execute(Actions::alternateScreenDisable(), Actions::cursorShow());
        fclose($this->events);
    }
}
