<?php

declare(strict_types=1);

use Thesis\Async\Trace\Internal\HtmlRecording;

if (PHP_SAPI !== 'cli' || !isset($argv[1], $argv[2])) {
    exit(1);
}

$output = @fopen('php://fd/3', 'w');
$ack = @fopen('php://fd/4', 'w');

if ($output === false || $ack === false) {
    exit(1);
}

$root = dirname(__DIR__, 3);
require is_file($root . '/autoload.php') ? $root . '/autoload.php' : $root . '/vendor/autoload.php';

HtmlRecording::write($argv[1], $output, $argv[2]);

if (!fclose($output) || fwrite($ack, '1') !== 1) {
    exit(1);
}
