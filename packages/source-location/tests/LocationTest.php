<?php

declare(strict_types=1);

namespace Thesis\SourceLocation;

use Composer\InstalledVersions;
use Testo\Assert;
use Testo\Test;

#[Test]
final class LocationTest
{
    public function keepsFileAndLine(): void
    {
        $location = Location::of('/app/src/foo.php', 12);

        Assert::same($location->file, '/app/src/foo.php');
        Assert::same($location->line, 12);
        Assert::same($location->short, '/app/src/foo.php:12');
        Assert::same((string) $location, '/app/src/foo.php:12');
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

    public function shortensFileUnderProjectRoot(): void
    {
        Assert::same(self::projectRoot() . '/' . Location::of(__FILE__, 1)->shortFile, __FILE__);
    }

    public function keepsFileIfProjectRootIsOutsideOpenBasedir(): void
    {
        $code = <<<'PHP'
            [, $vendor, $src] = $argv;
            require $vendor . '/autoload.php';
            set_error_handler(static function (int $type, string $message) {
                if ((error_reporting() & $type) !== 0) {
                    throw new \ErrorException($message);
                }

                return false;
            });
            ini_set('open_basedir', $src . ':' . $vendor);
            echo \Thesis\SourceLocation\Location::of('/elsewhere/foo.php', 1)->shortFile;
            PHP;
        $process = proc_open(
            command: [PHP_BINARY, '-r', $code, self::projectRoot() . '/vendor', \dirname(__DIR__) . '/src'],
            descriptor_spec: [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            pipes: $pipes,
        );
        \assert(\is_resource($process) && isset($pipes[1], $pipes[2]));

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

        Assert::same(proc_close($process), 0, $output);
        Assert::same($output, '/elsewhere/foo.php');
    }

    public function keepsFileOutsideProjectRoot(): void
    {
        Assert::same(Location::of('/elsewhere/foo.php', 1)->shortFile, '/elsewhere/foo.php');
    }

    /**
     * The monorepo, or the package itself when it is installed alone (`make test-alone`).
     */
    private static function projectRoot(): string
    {
        $root = realpath(InstalledVersions::getRootPackage()['install_path']);
        \assert($root !== false);

        return $root;
    }
}
