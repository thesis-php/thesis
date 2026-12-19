<?php

declare(strict_types=1);

namespace Thesis\Rector\Tests;

use Testo\Assert;
use Testo\Data\DataSet;
use Testo\Test;
use function Thesis\exceptionally;

#[Test]
final readonly class RectorTest
{
    #[DataSet(['promotion'], name: 'promote only outside internal API constructors')]
    #[DataSet(['stringable'], name: 'remove Stringable only with a declared __toString')]
    public static function appliesRuleInOnePass(string $name): void
    {
        $root = \dirname(__DIR__, 3);
        $file = sys_get_temp_dir() . "/{$name}-" . bin2hex(random_bytes(8)) . '.php';
        $fixture = exceptionally(static fn() => file_get_contents(__DIR__ . "/{$name}.php.inc"));
        $parts = explode("-----\n", $fixture, 2);
        \assert(isset($parts[1]));
        [$input, $expected] = $parts;
        exceptionally(static fn() => file_put_contents($file, $input));

        try {
            $command = escapeshellarg($root . '/vendor/bin/rector')
                . ' process --no-progress-bar --config=' . escapeshellarg($root . '/rector.php')
                . ' ' . escapeshellarg($file) . ' 2>&1';

            foreach (['', ' --dry-run'] as $options) {
                exceptionally(static function () use ($command, $options) {
                    exec($command . $options, $output, $status);
                    Assert::same($status, 0, implode("\n", $output));
                });
                Assert::same(exceptionally(static fn() => file_get_contents($file)), $expected);
            }
        } finally {
            @unlink($file);
        }
    }
}
