<?php

declare(strict_types=1);

namespace Thesis\SourceLocation\Library;

use Composer\InstalledVersions;
use Thesis\SourceLocation\CallSite;

/**
 * Stands for a library: CallSite::outside() skips this directory.
 */
final class Library
{
    public static function call(): ?CallSite
    {
        return self::inner();
    }

    /**
     * @param positive-int $limit
     */
    public static function callWithLimit(int $limit): ?CallSite
    {
        return CallSite::outside([__DIR__], $limit);
    }

    /**
     * @param non-empty-string $directory
     */
    public static function callSkipping(string $directory): ?CallSite
    {
        return CallSite::outside([$directory]);
    }

    public static function callSkippingEverything(): ?CallSite
    {
        $root = realpath(InstalledVersions::getRootPackage()['install_path']);
        \assert($root !== false);

        return CallSite::outside([__DIR__, $root]);
    }

    /**
     * @param callable(): ?CallSite $fn
     */
    public static function callBack(callable $fn): ?CallSite
    {
        return $fn();
    }

    /**
     * @return \Closure(): ?CallSite
     */
    public static function closure(): \Closure
    {
        return static fn() => CallSite::outside([__DIR__]);
    }

    /**
     * @return \Closure(): ?CallSite a method of an anonymous class
     */
    public static function anonymousMethod(): \Closure
    {
        return new class {
            public function call(): ?CallSite
            {
                return CallSite::outside([__DIR__]);
            }
        }->call(...);
    }

    /**
     * @return \Closure(): ?CallSite a closure declared in a method of an anonymous class
     */
    public static function closureOfAnonymousClass(): \Closure
    {
        return new class {
            /**
             * @return \Closure(): ?CallSite
             */
            public function make(): \Closure
            {
                return static fn() => CallSite::outside([__DIR__]);
            }
        }->make();
    }

    private static function inner(): ?CallSite
    {
        return CallSite::outside([__DIR__ . \DIRECTORY_SEPARATOR]);
    }
}
