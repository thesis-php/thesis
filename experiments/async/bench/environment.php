<?php

declare(strict_types=1);

function readSetting(string $path): ?string
{
    $value = @file_get_contents($path);

    return $value === false ? null : trim($value);
}

$cpus = pcntl_getcpuaffinity();
$topology = [];
foreach ($cpus as $cpu) {
    $base = "/sys/devices/system/cpu/cpu{$cpu}";
    $topology[$cpu] = [
        'package' => readSetting("$base/topology/physical_package_id"),
        'core' => readSetting("$base/topology/core_id"),
        'siblings' => readSetting("$base/topology/thread_siblings_list"),
        'governor' => readSetting("$base/cpufreq/scaling_governor"),
    ];
}
preg_match('/^model name\s*:\s*(.+)$/m', readSetting('/proc/cpuinfo') ?? '', $model);

echo json_encode([
    'utc' => gmdate(DATE_ATOM),
    'image' => getenv('LAB_IMAGE_ID'),
    'php' => PHP_VERSION,
    'zts' => PHP_ZTS,
    'kernel' => php_uname('r'),
    'arch' => php_uname('m'),
    'model' => $model[1] ?? null,
    'cpus' => $cpus,
    'server' => $cpus[1 % count($cpus)],
    'client' => $cpus[2 % count($cpus)],
    'topology' => $topology,
    'quota' => readSetting('/sys/fs/cgroup/cpu.max'),
    'memory' => readSetting('/sys/fs/cgroup/memory.max'),
    'opcache' => ini_get('opcache.enable_cli'),
    'jit' => ini_get('opcache.jit'),
    'seed' => getenv('THESIS_SEED'),
    'gc' => gc_status(),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
