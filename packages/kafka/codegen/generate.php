<?php

declare(strict_types=1);

namespace Thesis\Kafka\Generator;

use function Thesis\exceptionally;

/**
 * Generates src/Protocol/Generated/ from the schemas of Apache Kafka in codegen/schemas/messages/
 * and deletes the files that are no longer generated: `php packages/kafka/codegen/generate.php`.
 */
require_once \dirname(__DIR__, 3) . '/vendor/autoload.php';

$writer = new Writer\InMemoryWriter();

Generator::forPackage($writer)->generate(new SchemaSource\FilesystemSource([__DIR__ . '/schemas/messages']));

$output = \dirname(__DIR__) . '/' . Generator::OUTPUT_DIR;

exceptionally(static function () use ($output, $writer) {
    $files = new \RecursiveIteratorIterator(
        iterator: new \RecursiveDirectoryIterator($output, \FilesystemIterator::SKIP_DOTS),
    );

    /** @var \SplFileInfo $file */
    foreach ($files as $file) {
        $path = substr($file->getPathname(), \strlen($output) + 1);

        if (!isset($writer->files[$path])) {
            unlink($file->getPathname());
        }
    }

    foreach ($writer->files as $path => $contents) {
        $file = "{$output}/{$path}";

        if (!is_dir(\dirname($file))) {
            mkdir(\dirname($file), recursive: true);
        }

        file_put_contents($file, $contents);
    }
});
