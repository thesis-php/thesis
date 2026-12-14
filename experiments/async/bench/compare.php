<?php

declare(strict_types=1);

require '/repo/vendor/autoload.php';

use function Thesis\exceptionally;

function positive(string $input): int
{
    $value = filter_var($input, FILTER_VALIDATE_INT);
    if ($value === false || $value < 1) {
        throw new InvalidArgumentException('Expected a positive integer.');
    }

    return $value;
}

function record(string $file, array $row): void
{
    $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    exceptionally(static fn() => file_put_contents("data/$file.jsonl", $line, FILE_APPEND));
}

function median(array $samples): float
{
    sort($samples, SORT_NUMERIC);
    $last = count($samples) - 1;

    return ($samples[intdiv($last, 2)] + $samples[intdiv($last + 1, 2)]) / 2;
}

function measure(array $command, array $context): array
{
    $process = proc_open($command, [STDIN, ['pipe', 'w'], STDERR], $pipes);
    if ($process === false) {
        throw new RuntimeException('Cannot start benchmark.');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    if ($exit !== 0 || !$output) {
        throw new RuntimeException("Benchmark exited with status $exit.");
    }

    $metrics = [];
    $warm = [];
    $collections = 0;
    foreach (explode("\n", trim($output)) as $line) {
        $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        record('samples', $context + $row);
        if (isset($row['single'])) {
            $metrics['mixed.rps'] = $row['single']['rps'] + $row['pipe']['rps'];
            $metrics['single.p99_us'] = $row['single']['p99'];
            $metrics['batch.p99_us'] = $row['pipe']['p99'];
            $metrics['mixed.cpu_us'] = $row['cpu'];
            continue;
        }
        if (!isset($row['phase'])) {
            foreach (['enqueue', 'park', 'drain', 'checkpoint', 'io', 'cancel'] as $name) {
                $metrics["$name.ns"] = $row[$name];
            }
            $metrics['task.bytes'] = $row['bytes'];
            continue;
        }
        $phase = $row['phase'];
        if ($phase === 'open') {
            $metrics['heap.bytes_per_socket'] = $row['heap'] / $row['n'];
            $metrics['rss.bytes_per_socket'] = $row['rss'] / $row['n'];
        }
        if ($row['forced'] !== null) {
            $metrics["$phase.forced_ms"] = $row['forced']['us'] / 1000;
        } else {
            $metrics['auto.total_ms'] = ($metrics['auto.total_ms'] ?? 0) + $row['gc'] / 1000;
            $peak = max([0, ...array_column($row['events'], 'us')]);
            $metrics['auto.peak_ms'] = max($metrics['auto.peak_ms'] ?? 0, $peak / 1000);
        }
        if (preg_match('/^round([0-9]+)$/', $phase, $number) && (int) $number[1] >= 5) {
            $warm['rps'][] = $row['rps'];
            $warm['p99_us'][] = $row['p99'];
            $warm['cpu_us'][] = $row['cpu'] / $row['size'];
            $warm['handler_us'][] = $row['app'] / $row['size'];
            $collections += $row['runs'];
        }
        if ($row['size'] > 1) {
            $metrics["$phase.rps"] = $row['rps'];
            $metrics["$phase.p99_us"] = $row['p99'];
        }
    }

    if ($warm !== []) {
        $metrics['rounds5-12.gc_runs'] = $collections;
        foreach ($warm as $metric => $samples) {
            $metrics["rounds5-12.$metric"] = median($samples);
        }
    }

    return $metrics;
}

[, $left, $right, $scenario, $input, $repeats] = $argv;
$blocks = positive($repeats);
$size = positive($input === '' ? match ($scenario) {
    'stable' => '4000',
    'mixed' => '32',
    default => '1000',
} : $input);
if ($size > 15_000 || ($scenario === 'stable' && $size < 64) || ($scenario === 'mixed' && $size > 512)) {
    throw new InvalidArgumentException('Use 1–15000, at least 64 for stable and at most 512 for mixed.');
}
$cpus = pcntl_getcpuaffinity();
putenv('LAB_GENERATOR_CPU=' . $cpus[0]);
$series = [];
for ($block = 1; $block <= $blocks; ++$block) {
    $order = $block % 2 === 1 ? 'ABBA' : 'BAAB';
    $values = [];
    foreach (str_split($order) as $index => $side) {
        $arm = $side === 'A' ? $left : $right;
        $command = match ($scenario) {
            'auto', 'forced' => ['sh', 'run', 'tcp.php', $arm, $size, 'http', $scenario],
            'stable' => ['sh', 'run', 'stable.php', $arm, $size, 'http', 'auto'],
            'micro' => ['sh', 'run', 'micro.php', $arm, $size],
            'mixed' => ['sh', 'jit', 'tcp.php', $arm, $size, 'http', 'auto', 'mixed'],
            default => throw new InvalidArgumentException("Unknown scenario $scenario."),
        };
        $context = ['block' => $block, 'side' => $side, 'position' => $index + 1, 'scenario' => $scenario];
        $metrics = measure($command, $context);
        foreach ($metrics as $metric => $value) {
            $values[$metric][$side][] = $value;
        }
    }
    foreach ($values as $metric => $pair) {
        $baseline = median($pair['A']);
        $candidate = median($pair['B']);
        $delta = $baseline > 0 ? 100 * ($candidate / $baseline - 1) : null;
        $series[$metric][] = [$baseline, $candidate, $delta];
        record('blocks', compact('block', 'order', 'metric', 'baseline', 'candidate', 'delta'));
    }
    echo "$order $block/$blocks\n";
}
echo "A=$left B=$right, $scenario, n=$size. Delta = B/A - 1. Range = min/max block deltas.\n";
foreach ($series as $metric => $rows) {
    $baseline = median(array_column($rows, 0));
    $candidate = median(array_column($rows, 1));
    $deltas = array_filter(array_column($rows, 2), is_numeric(...));
    $range = count($deltas) === $blocks
        ? sprintf('%+.2f%% [%+.2f%%, %+.2f%%]', median($deltas), min($deltas), max($deltas))
        : 'n/a';
    printf("%-26s %12.3f %12.3f   %s\n", $metric, $baseline, $candidate, $range);
}
