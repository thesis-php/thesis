<?php

declare(strict_types=1);

namespace Thesis\Kafka\Generator\Writer;

use Nette\PhpGenerator;
use Thesis\Kafka\Generator\Printer;
use Thesis\Kafka\Generator\Writer;

/**
 * @internal
 */
final class InMemoryWriter implements Writer
{
    /**
     * @var array<non-empty-string, string> the contents of each file by its path relative to the directory
     *     of the generated code
     */
    public private(set) array $files = [];

    public function __construct(
        private readonly PhpGenerator\Printer $printer = new Printer(),
    ) {}

    public function write(string $file, PhpGenerator\PhpNamespace $namespace): void
    {
        $this->files["{$file}.php"] = Printer::file($this->printer, $namespace);
    }
}
