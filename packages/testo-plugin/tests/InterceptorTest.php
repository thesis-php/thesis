<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin;

use Internal\Container\ObjectContainer;
use Internal\Path;
use Testo\Application\Config\DefaultServicesConfig;
use Testo\Assert;
use Testo\Common\Messenger;
use Testo\Core\Context\CaseInfo;
use Testo\Core\Context\Identity\SuiteIdentity;
use Testo\Core\Context\TestInfo;
use Testo\Core\Context\TestResult;
use Testo\Core\Definition\CaseDefinition;
use Testo\Core\Definition\TestDefinition;
use Testo\Core\Log\Level;
use Testo\Core\Value\Status;
use Testo\Expect;
use Testo\Pipeline\InterceptorProvider;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\TestoPlugin\Internal\PhpErrorsInterceptor;
use Thesis\TestoPlugin\Internal\PhpErrorsPlugin;
use Thesis\TestoPlugin\Internal\RandomizeScheduleInterceptor;
use Thesis\TestoPlugin\Internal\VirtualTimeInterceptor;
use function Thesis\Async\async;
use function Thesis\Async\block;
use function Thesis\Async\now;
use function Thesis\Async\randomizeSchedule;
use function Thesis\Time\sec;

#[Test]
final class InterceptorTest
{
    public function reportsTheConfiguredSeedOnlyOnFailure(): void
    {
        $info = self::info();
        $messenger = self::messenger();
        $interceptor = new RandomizeScheduleInterceptor($messenger);

        self::withSeed('0', static function () use ($info, $messenger, $interceptor) {
            $expectedOrder = randomizeSchedule(self::callbackOrder(...), seed: 0);
            $passed = $interceptor->runTest(
                $info,
                static fn(TestInfo $test) => new TestResult($test, Status::Passed, self::callbackOrder()),
            );
            Assert::same($passed->result, $expectedOrder);
            Assert::true($messenger->getMessages()->isEmpty());

            $failed = new TestResult($info, Status::Failed);
            Assert::same($interceptor->runTest($info, static fn() => $failed), $failed);
            $messages = $messenger->getMessages()->channel('schedule');
            Assert::same(array_column($messages, 'level'), [Level::Warning]);
            Assert::same(array_column($messages, 'content'), ['Seed 0: replay with THESIS_SEED=0.']);
        });
    }

    public function reportsTheSeedWhenTheTestThrows(): void
    {
        $info = self::info();
        $messenger = self::messenger();
        $interceptor = new RandomizeScheduleInterceptor($messenger);
        $error = new \RuntimeException('test failed');

        self::withSeed('-42', static function () use ($info, $messenger, $interceptor, $error) {
            try {
                $interceptor->runTest($info, static fn() => throw $error);
            } catch (\RuntimeException $caught) {
                Assert::same($caught, $error);
            }

            $messages = $messenger->getMessages()->channel('schedule');
            Assert::same(array_column($messages, 'content'), ['Seed -42: replay with THESIS_SEED=-42.']);
        });
    }

    public function choosesAReplayableSeedWhenNoneIsProvided(): void
    {
        foreach ([null, ''] as $seed) {
            self::withSeed($seed, static function () {
                $info = self::info();
                $messenger = self::messenger();
                $interceptor = new RandomizeScheduleInterceptor($messenger);
                $interceptor->runTest($info, static fn() => new TestResult($info, Status::Failed));
                $messages = $messenger->getMessages()->channel('schedule');
                Assert::same(\count($messages), 1);
                $content = $messages[0]->content ?? '';
                Assert::same(preg_match('/^Seed ([0-9]+): replay with THESIS_SEED=\1\.$/D', $content), 1);
            });
        }
    }

    public function rejectsAnInvalidSeed(): void
    {
        Expect::exception(\ValueError::class)->withMessage('THESIS_SEED must be an integer, "invalid" given.');

        self::withSeed('invalid', static function () {
            $info = self::info();
            new RandomizeScheduleInterceptor(self::messenger())->runTest(
                $info,
                static fn() => new TestResult($info, Status::Passed),
            );
        });
    }

    public function virtualTimeWrapsTheTestBody(): void
    {
        $info = self::info();
        $expected = new TestResult($info, Status::Passed);
        $result = new VirtualTimeInterceptor()->runTest($info, static function () use ($expected) {
            $start = now();
            block(sec(1));
            Assert::equals(now()->sub($start), sec(1));

            return $expected;
        });
        Assert::same($result, $expected);
    }

    public function restoresThePreviousErrorHandlerWhenTheTestThrows(): void
    {
        $info = self::info();
        $container = self::container();
        new PhpErrorsPlugin()->configure($container);
        $handlers = $container->get(InterceptorProvider::class)->fromConfig(PhpErrorsInterceptor::class);
        $interceptor = $handlers[0] ?? null;
        Assert::instanceOf($interceptor, PhpErrorsInterceptor::class);
        $previous = get_error_handler();
        $error = new \RuntimeException('test failed');

        try {
            $interceptor->runTest($info, static fn() => throw $error);
        } catch (\RuntimeException $caught) {
            Assert::same($caught, $error);
        }

        Assert::same(get_error_handler(), $previous);
    }

    /**
     * @return list<int>
     */
    private static function callbackOrder(): array
    {
        $order = [];

        async(static function (Group $group) use (&$order) {
            foreach (range(1, 8) as $item) {
                $group->task(static function () use (&$order, $item) {
                    $order[] = $item;
                });
            }
        });

        return $order;
    }

    private static function info(): TestInfo
    {
        $definition = new CaseDefinition('test', 'test', Path::create(__FILE__));

        return new TestInfo(
            name: 'test',
            caseInfo: new CaseInfo($definition, new SuiteIdentity('suite')),
            testDefinition: new TestDefinition(new \ReflectionMethod(self::class, 'info')),
        );
    }

    private static function messenger(): Messenger
    {
        return self::container()->get(Messenger::class);
    }

    private static function container(): ObjectContainer
    {
        $container = new ObjectContainer();
        new DefaultServicesConfig()->configure($container);

        return $container;
    }

    /**
     * @param \Closure(): void $test
     */
    private static function withSeed(?string $seed, \Closure $test): void
    {
        $previous = getenv('THESIS_SEED');
        putenv($seed === null ? 'THESIS_SEED' : "THESIS_SEED={$seed}");

        try {
            $test();
        } finally {
            putenv($previous === false ? 'THESIS_SEED' : "THESIS_SEED={$previous}");
        }
    }
}
