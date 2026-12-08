<?php

declare(strict_types=1);

namespace Thesis;

use Testo\Assert;
use Testo\Expect;
use Testo\Lifecycle\AfterTest;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use function Thesis\Exceptionally\deprecate;

#[Test]
final class ExceptionallyTest
{
    /**
     * @var list<string>
     */
    private array $passedOn = [];

    #[BeforeTest]
    public function installPrevious(): void
    {
        $this->passedOn = [];
        set_error_handler(function (int $_level, string $message) {
            $this->passedOn[] = $message;

            return true;
        });
    }

    #[AfterTest]
    public function restorePrevious(): void
    {
        restore_error_handler();
    }

    public function returnsTheValue(): void
    {
        $value = exceptionally(static fn() => 42);

        Assert::same($value, 42);
        trigger_error('after', E_USER_WARNING);
        Assert::same($this->passedOn, ['after']);
    }

    public function throwsAnError(): void
    {
        Expect::exception(\ErrorException::class)->withMessage('boom');

        exceptionally(static fn() => trigger_error('boom', E_USER_WARNING));
    }

    public function keepsTheSeverityAndThePlace(): void
    {
        $line = __LINE__ + 1;
        $error = self::errorOf(static fn() => exceptionally(static fn() => trigger_error('boom', E_USER_NOTICE)));

        Assert::same($error->getSeverity(), E_USER_NOTICE);
        Assert::same($error->getFile(), __FILE__);
        Assert::same($error->getLine(), $line);
    }

    public function restoresThePreviousHandlerAfterAnError(): void
    {
        self::errorOf(static fn() => exceptionally(static fn() => trigger_error('boom', E_USER_WARNING)));

        trigger_error('after', E_USER_WARNING);
        Assert::same($this->passedOn, ['after']);
    }

    public function innermostCallChoosesWhetherToThrowSuppressedErrors(): void
    {
        $error = self::errorOf(static fn() => exceptionallyIfReported(static function () {
            exceptionally(static fn() => @trigger_error('inner', E_USER_WARNING));
        }));
        Assert::same($error->getMessage(), 'inner');

        $error = self::errorOf(static fn() => exceptionally(static function () {
            exceptionallyIfReported(static fn() => @trigger_error('forwarded', E_USER_WARNING));
            @trigger_error('outer', E_USER_WARNING);
        }));
        Assert::same($error->getMessage(), 'outer');
        Assert::same($this->passedOn, ['forwarded']);
    }

    public function throwsAReportedErrorAtASelectedLevel(): void
    {
        $error = self::errorOf(static fn() => exceptionallyIfReported(
            fn: static fn() => trigger_error('reported', E_USER_WARNING),
            levels: E_USER_WARNING,
        ));

        Assert::same($error->getMessage(), 'reported');
        Assert::same($this->passedOn, []);
    }

    public function passesASuppressedErrorOn(): void
    {
        exceptionallyIfReported(static fn() => @trigger_error('suppressed', E_USER_WARNING));

        Assert::same($this->passedOn, ['suppressed']);
    }

    public function skipsTheStandardHandlerWhenThePreviousOneHandlesTheError(): void
    {
        error_clear_last();

        exceptionallyIfReported(static fn() => @trigger_error('suppressed', E_USER_WARNING));

        Assert::null(error_get_last());
    }

    public function passesToTheStandardHandlerWhenThePreviousOneReturnsFalse(): void
    {
        set_error_handler(static fn() => false);
        error_clear_last();

        try {
            exceptionallyIfReported(static fn() => @trigger_error('suppressed', E_USER_WARNING));
        } finally {
            restore_error_handler();
        }

        Assert::same(error_get_last()['message'] ?? null, 'suppressed');
    }

    public function passesDeprecationsOnByDefault(): void
    {
        exceptionally(static fn() => deprecate('deprecated'));

        Assert::same($this->passedOn, ['deprecated']);
    }

    public function throwsALevelGiven(): void
    {
        Expect::exception(\ErrorException::class)->withMessage('deprecated');

        exceptionally(static fn() => deprecate('deprecated'), E_ALL);
    }

    public function passesOnALevelNotGiven(): void
    {
        exceptionally(static fn() => trigger_error('notice', E_USER_NOTICE), E_USER_WARNING);

        Assert::same($this->passedOn, ['notice']);
    }

    public function returnsAFalsyValueOtherThanFalse(): void
    {
        Assert::same(exceptionally(static fn() => 0), 0);
        Assert::same(exceptionally(static fn() => ''), '');
        Assert::null(exceptionally(static fn() => null));
    }

    public function throwsWhenFalseIsReturned(): void
    {
        $error = self::errorOf(static fn() => exceptionally(static fn() => false));

        Assert::same($error->getMessage(), 'The function returned false and no error was thrown');
        Assert::same($error->getSeverity(), E_WARNING);
        trigger_error('after', E_USER_WARNING);
        Assert::same($this->passedOn, ['after']);
    }

    public function throwsWhenFalseIsReturnedAfterASuppressedError(): void
    {
        $error = self::errorOf(static fn() => exceptionallyIfReported(static function () {
            @trigger_error('suppressed', E_USER_WARNING);

            return false;
        }));

        Assert::same($error->getMessage(), 'The function returned false and no error was thrown');
        Assert::same($this->passedOn, ['suppressed']);
    }

    public function appliesTheLevelsOfTheInnermostCall(): void
    {
        $error = self::errorOf(static fn() => exceptionally(static function () {
            exceptionally(static fn() => trigger_error('inner', E_USER_NOTICE), E_USER_WARNING);
            trigger_error('outer', E_USER_NOTICE);
        }));

        Assert::same($error->getMessage(), 'outer');
        Assert::same($this->passedOn, ['inner']);
    }

    /**
     * @param callable(): mixed $fn
     */
    private static function errorOf(callable $fn): \ErrorException
    {
        try {
            $fn();
        } catch (\ErrorException $error) {
            return $error;
        }

        Assert::fail('No \ErrorException was thrown.');
    }
}
