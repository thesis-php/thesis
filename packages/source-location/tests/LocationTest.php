<?php

declare(strict_types=1);

namespace Thesis\SourceLocation;

use Testo\Assert;
use Testo\Test;

#[Test]
final class LocationTest
{
    public function keepsFileAndLine(): void
    {
        $location = Location::of(__FILE__, 12);

        Assert::same($location->file, __FILE__);
        Assert::same($location->line, 12);
        Assert::same((string) $location, __FILE__ . ':12');
    }

    public function resolvesCodeOfEval(): void
    {
        Assert::equals(Location::of("/app/src/foo.php(7) : eval()'d code", 3), Location::of('/app/src/foo.php', 7));
    }

    public function resolvesNestedEvalToOutermost(): void
    {
        Assert::equals(
            actual: Location::of("/app/src/foo.php(7) : eval()'d code(2) : eval()'d code", 1),
            expected: Location::of('/app/src/foo.php', 7),
        );
    }

    public function keepsEvalOfLineZero(): void
    {
        $file = "/app/src/foo.php(0) : eval()'d code";

        Assert::same(Location::of($file, 3)->file, $file);
    }

    public function keepsEvalMarkerInsideDirectoryName(): void
    {
        $file = "/app/cache(2) : eval()'d code/lib.php";

        Assert::same(Location::of($file, 8)->file, $file);
        Assert::same(Location::of($file . "(6) : eval()'d code", 8)->file, $file);
    }

    public function resolvesEvalOfFileWithNewline(): void
    {
        Assert::equals(Location::of("/app/a\nb/foo.php(7) : eval()'d code", 3), Location::of("/app/a\nb/foo.php", 7));
    }

    public function locatesClass(): void
    {
        $object = new class {};
        $line = __LINE__ - 1;

        Assert::equals(Location::ofClass(new \ReflectionClass($object)), Location::of(__FILE__, $line));
        Assert::null(Location::ofClass(new \ReflectionClass(\stdClass::class)));
    }

    public function locatesFunction(): void
    {
        $closure = static fn() => null;

        Assert::equals(Location::ofFunction(new \ReflectionFunction($closure)), Location::of(__FILE__, __LINE__ - 2));
    }

    public function locatesFunctionDeclaredInEval(): void
    {
        /** @var \Closure */
        $closure = eval('return eval("return static fn() => null;");');

        Assert::equals(Location::ofFunction(new \ReflectionFunction($closure)), Location::of(__FILE__, __LINE__ - 2));
    }

    public function doesNotLocateInternalFunction(): void
    {
        Assert::null(Location::ofFunction(new \ReflectionFunction('strlen')));
    }

    public function doesNotLocateFunctionWithoutFile(): void
    {
        $function = new class (static fn() => null) extends \ReflectionFunction {
            #[\Override]
            public function getFileName(): string
            {
                return '';
            }
        };

        Assert::null(Location::ofFunction($function));
    }
}
