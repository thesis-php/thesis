<?php

declare(strict_types=1);

namespace Thesis\SourceLocation;

use Testo\Assert;
use Testo\Test;
use Thesis\SourceLocation\Library\Library;

#[Test]
final class CallSiteTest
{
    public function skipsFrameWithoutFunction(): void
    {
        Assert::null(CallSite::fromFrame(['file' => __FILE__, 'line' => __LINE__]));
    }

    public function skipsFrameWithoutSourceLine(): void
    {
        Assert::null(CallSite::fromFrame(['file' => __FILE__, 'function' => __FUNCTION__]));
        Assert::null(CallSite::fromFrame(['file' => __FILE__, 'line' => 0, 'function' => __FUNCTION__]));
        Assert::null(CallSite::fromFrame(['file' => '', 'line' => 1, 'function' => __FUNCTION__]));
    }

    public function skipsCallsUnderTheFilesystemRoot(): void
    {
        Assert::null(CallSite::outside(['/'], 1));
    }

    public function keepsCallWhenDirectoryMatchesOnlyPartOfItsPath(): void
    {
        $site = CallSite::outside([__DIR__ . '/CallSite'], 1);

        Assert::equals($site?->location, Location::of(__FILE__, __LINE__ - 2));
    }

    public function acceptsDirectoryWithNullByte(): void
    {
        $site = CallSite::outside(["/missing\0directory"], 1);

        Assert::equals($site?->location, Location::of(__FILE__, __LINE__ - 2));
    }

    public function capturesTheImmediateCall(): void
    {
        $capture = static fn() => CallSite::immediate();
        $site = $capture();

        Assert::equals($site?->location, Location::of(__FILE__, __LINE__ - 2));
    }

    public function findsCallOfLibrary(): void
    {
        $callSite = Library::call();
        $line = __LINE__ - 1;

        Assert::equals($callSite, new CallSite(
            location: Location::of(__FILE__, $line),
            function: 'call',
            class: Library::class,
        ));
    }

    public function findsCallWrittenInEval(): void
    {
        $callSite = eval('return \Thesis\SourceLocation\Library\Library::call();');
        $line = __LINE__ - 1;

        Assert::equals($callSite, new CallSite(
            location: Location::of(__FILE__, $line),
            function: 'call',
            class: Library::class,
        ));
    }

    public function findsCallInClosureCalledByLibrary(): void
    {
        $callSite = Library::callBack(static fn() => Library::call());

        Assert::same($callSite?->location->file, __FILE__);
        Assert::same($callSite->location->line, __LINE__ - 3);
        Assert::same($callSite->function, 'call');
    }

    public function namesClosureAsPhpNamesIt(): void
    {
        $closure = Library::closure();
        $callSite = $closure();
        $declaredAt = Location::ofFunction(new \ReflectionFunction($closure))?->line;

        Assert::same($callSite?->function, '{closure:' . Library::class . '::closure():' . $declaredAt . '}');
    }

    public function capturesMethodOfAnonymousClass(): void
    {
        $callSite = Library::anonymousMethod()();

        Assert::same($callSite?->function, 'call');
    }

    public function capturesClosureOfAnonymousClass(): void
    {
        $closure = Library::closureOfAnonymousClass();
        $callSite = $closure();
        $declaredAt = Location::ofFunction(new \ReflectionFunction($closure))?->line;

        Assert::same($callSite?->function, '{closure:' . $callSite?->class . '::make():' . $declaredAt . '}');
    }

    public function skipsRelativeDirectory(): void
    {
        $previous = getcwd();
        \assert($previous !== false);
        chdir(__DIR__);

        try {
            $site = Library::callSkipping('Library/.');
            $line = __LINE__ - 1;
        } finally {
            chdir($previous);
        }

        Assert::equals($site?->location, Location::of(__FILE__, $line));
    }

    public function looksThroughLimitedFrames(): void
    {
        Assert::null(Library::callWithLimit(1));
        $callSite = Library::callWithLimit(2);
        $line = __LINE__ - 1;

        Assert::equals($callSite, new CallSite(
            location: Location::of(__FILE__, $line),
            function: 'callWithLimit',
            class: Library::class,
        ));
    }

    public function returnsNullIfEveryCallIsSkipped(): void
    {
        Assert::null(Library::callSkippingEverything());
    }
}
