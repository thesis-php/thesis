<?php

declare(strict_types=1);

$arm = $argv[1];
$variant = $arm;
$spawn = str_ends_with($arm, '-spawn');
if ($spawn) {
    $arm = substr($arm, 0, -6);
}
$count = (int) $argv[2];
$raw = $arm === 'fiber';
require __DIR__ . '/' . ($raw ? 'main' : $arm) . '/vendor/autoload.php';

set_error_handler(static function ($level, $message, $file, $line) {
    if (error_reporting() & $level) {
        throw new ErrorException($message, 0, $level, $file, $line);
    }
});

function check(bool $ok): void
{
    if (!$ok) {
        throw new RuntimeException('Unexpected result');
    }
}

function emit(array $row): void
{
    global $variant, $count;
    echo json_encode(['arm' => $variant, 'n' => $count] + $row, JSON_THROW_ON_ERROR), "\n";
}

function collect(): array
{
    $roots = gc_status()['roots'];
    $start = hrtime(true);
    $collected = gc_collect_cycles();

    return ['us' => (hrtime(true) - $start) / 1000, 'roots' => $roots, 'cycles' => $collected];
}

function rss(): int
{
    preg_match('/VmRSS:\s*(\d+)/', file_get_contents('/proc/self/status'), $matches);

    return (int) $matches[1] * 1024;
}

function pin(int $index): void
{
    $cpus = pcntl_getcpuaffinity();
    check(pcntl_setcpuaffinity(null, [$cpus[$index % count($cpus)]]));
}
