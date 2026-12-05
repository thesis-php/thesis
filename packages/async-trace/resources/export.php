<?php

declare(strict_types=1);
use Thesis\Async\Trace\Internal\HtmlRecording;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$args = $argv ?? [];
$withSource = ($args[1] ?? '') === '--with-source';
$file = $args[$withSource ? 2 : 1] ?? '';

if (isset($args[$withSource ? 3 : 2]) || !is_file($file)) {
    fwrite(STDERR, "Usage: php export.php [--with-source] <recording.ndjson> > recording.trace.html\n");
    exit(1);
}

$root = dirname(__DIR__, 3);
require is_file($root . '/autoload.php') ? $root . '/autoload.php' : $root . '/vendor/autoload.php';

try {
    HtmlRecording::write($file, STDOUT, $withSource);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
