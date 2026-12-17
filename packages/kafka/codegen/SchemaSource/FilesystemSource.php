<?php

declare(strict_types=1);

namespace Thesis\Kafka\Generator\SchemaSource;

use Thesis\Kafka\Generator\SchemaSource;
use function Thesis\exceptionally;

/**
 * @internal
 */
final readonly class FilesystemSource implements SchemaSource
{
    /**
     * @param non-empty-list<non-empty-string> $paths the directories to read the JSON schemas from, recursively
     */
    public function __construct(
        private array $paths,
    ) {}

    /**
     * Yields the schemas sorted by path, so that the generated code does not depend on the order of the directory.
     *
     * @throws \ErrorException if a schema cannot be read
     * @throws \RuntimeException if a schema is empty
     */
    public function schemas(): iterable
    {
        foreach ($this->paths as $path) {
            $files = [];

            $iterator = new \RecursiveIteratorIterator(
                iterator: new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            );

            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'json') {
                    $files[] = $file->getPathname();
                }
            }

            sort($files);

            foreach ($files as $file) {
                $contents = exceptionally(static fn() => file_get_contents($file));

                if ($contents === '') {
                    throw new \RuntimeException("The schema {$file} is empty.");
                }

                yield $contents;
            }
        }
    }
}
