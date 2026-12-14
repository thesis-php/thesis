<?php

declare(strict_types=1);

function median(array $values): float
{
    sort($values, SORT_NUMERIC);
    $last = count($values) - 1;

    return ($values[intdiv($last, 2)] + $values[intdiv($last + 1, 2)]) / 2;
}

function flatten(array $row, string $prefix = ''): array
{
    $result = [];
    foreach ($row as $name => $value) {
        if (is_numeric($value)) {
            $result[$prefix . $name] = $value;
        } elseif (is_array($value)) {
            $result += flatten($value, $prefix . $name . '_');
        }
    }

    return $result;
}

$records = [];
$columns = [];
foreach (glob(__DIR__ . '/data/*.jsonl') as $path) {
    $file = basename($path, '.jsonl');
    if (in_array($file, ['stress', 'lifetime', 'safety'], true)) {
        continue;
    }
    $serial = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $family = match ($file) {
            'micro', 'final-micro', 'final-cancel', 'pre-micro', 'test-micro', 'cancel' => 'tasks',
            'load', 'final-load' => 'load',
            'reach', 'capture', 'graph' => $file,
            'shape', 'repeat-shape' => 'shape',
            'final-capture' => 'capture',
            'pooled', 'final-pool', 'test-pool', 'pre-pool' => 'pooled',
            default => str_ends_with($file, '-graph') ? 'graph' : 'tcp',
        };
        $phase = $row['phase'] ?? $row['kind'] ?? $row['pattern'] ?? $row['model'] ?? '';
        if ($family === 'capture' || $family === 'shape') {
            $phase = ($phase ?: 'width') . '-' . $row['width'];
        }
        if ($file === 'ramp' && in_array($phase, ['repeat', 'grow'], true)) {
            $serial[$phase] = ($serial[$phase] ?? 0) + 1;
            $phase .= 1 + ($serial[$phase] + 1) % 2;
        }
        $key = implode(',', [$file, $row['arm'], $row['n'], $row['type'] ?? '', $row['policy'] ?? '', $phase]);
        if (isset($row['events'])) {
            $row['maxPass_us'] = max([0, ...array_column($row['events'], 'us')]);
            $row['maxOverlap_us'] = max([0, ...array_column($row['events'], 'overlap')]);
            unset($row['events']);
        }
        if ($family === 'tcp' && $row['size'] > 0) {
            $row['cpuPerReply_us'] = $row['cpu'] / $row['size'];
            $row['handlerPerReply_us'] = $row['app'] / $row['size'];
            if ($phase === 'open') {
                $row['heapPerSocket_B'] = $row['heap'] / $row['n'];
                $row['rssPerSocket_B'] = $row['rss'] / $row['n'];
            }
        }
        unset($row['n'], $row['i']);
        $flat = flatten($row);
        $records[$family][$key][] = $flat;
        $columns[$family] = ($columns[$family] ?? []) + $flat;
    }
}
foreach ($records as $family => $series) {
    $output = fopen(__DIR__ . "/data/$family-summary.csv", 'wb');
    $fields = array_keys($columns[$family]);
    fputcsv($output, ['source', 'arm', 'n', 'type', 'policy', 'phase', 'samples', ...$fields], escape: '');
    foreach ($series as $key => $samples) {
        $out = [...explode(',', $key), count($samples)];
        foreach ($fields as $field) {
            $values = array_column($samples, $field);
            $out[] = $values === [] ? '' : round(median($values), 4);
        }
        fputcsv($output, $out, escape: '');
    }
    fclose($output);
}
