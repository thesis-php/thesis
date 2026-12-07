<?php

declare(strict_types=1);
use Thesis\Async\Trace\Internal\HtmlRecording;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$args = $argv ?? [];
$snapshot = ($args[1] ?? '') === '--snapshot';
$withSource = ($args[1] ?? '') === '--with-source';
$index = $snapshot || $withSource ? 2 : 1;
$file = $args[$index] ?? '';

if (isset($args[$index + 1]) || !is_file($file)) {
    fwrite(STDERR, "Usage: php export.php [--with-source] <recording.jsonl> > recording.trace.html\n");
    exit(1);
}

$root = dirname(__DIR__, 3);
require is_file($root . '/autoload.php') ? $root . '/autoload.php' : $root . '/vendor/autoload.php';

try {
    if ($snapshot) {
        $output = @fopen('php://fd/3', 'w');
        $ack = @fopen('php://fd/4', 'w');

        if ($output === false || $ack === false) {
            exit(1);
        }

        HtmlRecording::write($file, $output, withSource: true);

        if (!fclose($output) || fwrite($ack, '1') !== 1) {
            exit(1);
        }
    } else {
        HtmlRecording::write($file, STDOUT, $withSource);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
