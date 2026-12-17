<?php

declare(strict_types=1);

namespace Thesis\Twig;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Http\Server\Response;
use Thesis\Io\ReadFailed;
use Thesis\Io\StreamClosed;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;
use function Thesis\Async\async;
use function Thesis\Async\throwIfCancelled;

#[Test]
final class StreamTest
{
    public static function streamsAnHtmlResponseInReaderSizedPieces(): void
    {
        $twig = new Environment(new ArrayLoader(['page' => '{{ content }}!']), ['use_yield' => true]);
        $content = str_repeat('a', 8192);
        $response = Response::html(stream($twig->load('page'), ['content' => $content]));
        Assert::same($response->headers->get('Content-Type'), 'text/html; charset=utf-8');
        $body = $response->takeBody();
        Assert::same($body->read(1), 'a');
        Assert::same($body->read(8192), substr($content, 1));
        Assert::same($body->read(8192), '!');
        Assert::null($body->read(8192));
        $body->close();
    }

    public static function batchesEscapedFragmentsAndDrainsTheTail(): void
    {
        $twig = new Environment(new ArrayLoader(['page' => 'a{{ name }}b{{ id }}']), ['use_yield' => true]);
        $body = stream($twig->load('page'), ['name' => '<', 'id' => 42], chunkSize: 5);

        Assert::same($body->read(20), 'a&lt;');
        Assert::same($body->read(20), 'b42');
        Assert::null($body->read(20));
    }

    public static function stopsAtTwigFlushAndKeepsRequestsSeparate(): void
    {
        $source = '{% flush %}{{ name }}{% flush %}{% flush %}{{ tail }}{% flush %}';
        $loader = new ArrayLoader(['page' => $source]);
        $twig = new Environment($loader, ['use_yield' => true, 'strict_variables' => true]);
        $template = $twig->load('page');
        $first = stream($template, ['name' => 'first']);
        $second = stream($template, ['name' => 'second', 'tail' => '!']);

        Assert::same($first->read(20), 'first');
        Assert::same($second->read(20), 'second');
        $first->close();
        Assert::same($second->read(20), '!');
        Assert::null($second->read(20));
        Assert::same($template->render(['name' => 'hello', 'tail' => '!']), 'hello!');

        Expect::exception(StreamClosed::class);
        $first->read(20);
    }

    public static function treatsAnEmptyInterpolationAsAFlush(): void
    {
        $twig = new Environment(new ArrayLoader(['page' => 'a{{ value }}b']), ['use_yield' => true]);
        $body = stream($twig->load('page'), ['value' => '']);

        Assert::same($body->read(20), 'a');
        Assert::same($body->read(20), 'b');
        Assert::null($body->read(20));
    }

    public static function keepsCapturedOutputTogether(): void
    {
        $source = 'a{% set value %}b{% flush %}c{% endset %}{{ value }}d';
        $twig = new Environment(new ArrayLoader(['page' => $source]), ['use_yield' => true]);
        $body = stream($twig->load('page'));

        Assert::same($body->read(20), 'abcd');
        Assert::null($body->read(20));
    }

    public static function receivesNoFlushFragmentWhenUseYieldIsDisabled(): void
    {
        $twig = new Environment(new ArrayLoader(['page' => 'a{% flush %}b']), ['use_yield' => false]);
        $body = stream($twig->load('page'));

        Assert::same($body->read(20), 'ab');
        Assert::null($body->read(20));
    }

    public static function defersRenderingUntilRead(): void
    {
        $twig = new Environment(new ArrayLoader(['page' => '{{ missing }}']), ['strict_variables' => true]);
        $body = stream($twig->load('page'));

        Expect::exception(ReadFailed::class);
        $body->read(20);
    }

    public static function preservesCancellationThroughTwig(): void
    {
        async(static function (Group $group) {
            $twig = new Environment(new ArrayLoader(['page' => '{{ cancel() }}']), ['use_yield' => true]);
            $twig->addFunction(new TwigFunction('cancel', static function () use ($group) {
                $group->cancelChildren();
                throwIfCancelled();
            }));
            $body = stream($twig->load('page'));
            $reading = $group->task(static fn() => $body->read(20));

            Expect::exception(TaskCancelled::class);
            $reading->await();
        });
    }
}
