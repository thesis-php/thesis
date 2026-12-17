<?php

declare(strict_types=1);

namespace Thesis\Twig;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Async\Group;
use Thesis\Async\TaskCancelled;
use Thesis\Http\Status;
use Thesis\Io\ReadFailed;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use Twig\Loader\ArrayLoader;
use Twig\TwigFunction;
use function Thesis\Async\async;
use function Thesis\Async\throwIfCancelled;

#[Test]
final class RendererTest
{
    public static function rendersAnEscapedPageWithTheRequestedStatus(): void
    {
        $twig = new Environment(new ArrayLoader(['page' => '<p>{{ message }}</p>']));
        $renderer = new Renderer($twig);
        $response = $renderer->render('page', ['message' => '<'], status: Status::NOT_FOUND);

        Assert::same($response->status, Status::NOT_FOUND);
        Assert::same($response->headers->get('Content-Type'), 'text/html; charset=utf-8');
        $body = $response->takeBody();
        Assert::true($body->isBuffered);
        Assert::same($body->read(100), '<p>&lt;</p>');
        Assert::null($body->read(100));
        $body->close();
    }

    public static function streamsWithTheRequestedStatusAndChunkSize(): void
    {
        $twig = new Environment(new ArrayLoader(['page' => 'a{{ value }}b']), ['use_yield' => true]);
        $renderer = new Renderer($twig);
        $response = $renderer->stream('page', ['value' => 'x'], status: Status::CREATED, chunkSize: 2);

        Assert::same($response->status, Status::CREATED);
        Assert::same($response->headers->get('Content-Type'), 'text/html; charset=utf-8');
        $body = $response->takeBody();
        Assert::false($body->isBuffered);
        Assert::same($body->read(100), 'ax');
        Assert::same($body->read(100), 'b');
        Assert::null($body->read(100));
        $body->close();
    }

    public static function acceptsLoadedTemplatesAndDefaultsToOk(): void
    {
        $twig = new Environment(new ArrayLoader(['page' => 'a{% flush %}b']), ['use_yield' => true]);
        $renderer = new Renderer($twig);
        $template = $twig->load('page');

        $rendered = $renderer->render($template);
        Assert::same($rendered->status, Status::OK);
        Assert::same($rendered->takeBody()->read(100), 'ab');

        $streamed = $renderer->stream($template);
        Assert::same($streamed->status, Status::OK);
        $body = $streamed->takeBody();
        Assert::same($body->read(100), 'a');
        Assert::same($body->read(100), 'b');
        $body->close();
    }

    public static function usesTheTemplateExtensionForBothResponseModes(): void
    {
        $types = [
            'index.html.twig' => 'text/html; charset=utf-8',
            'public/robots.txt.twig' => 'text/plain; charset=utf-8',
            'theme.dark.css.twig' => 'text/css; charset=utf-8',
            'sitemap.xml.twig' => 'application/xml',
            'data.json.twig' => 'application/json',
            'icon.svg.twig' => 'image/svg+xml',
            'export.csv' => 'text/csv; charset=utf-8',
            'page.twig' => 'text/html; charset=utf-8',
            'page.unknown-format.twig' => 'text/html; charset=utf-8',
        ];
        $twig = new Environment(new ArrayLoader(array_fill_keys(array_keys($types), 'content')));
        $renderer = new Renderer($twig);

        foreach ($types as $name => $type) {
            Assert::same($renderer->render($name)->headers->get('Content-Type'), $type);
            Assert::same($renderer->stream($twig->load($name))->headers->get('Content-Type'), $type);
        }
    }

    public static function usesTheConfiguredCharsetOnlyForTextAndLeavesEscapingToTwig(): void
    {
        $loader = new ArrayLoader(['name.txt.twig' => '{{ name }}', 'index' => '', 'data.json.twig' => '{}']);
        $twig = new Environment($loader, ['charset' => 'ISO-8859-1', 'autoescape' => 'html']);
        $renderer = new Renderer($twig);
        $response = $renderer->render('name.txt.twig', ['name' => 'A&B']);

        Assert::same($response->headers->get('Content-Type'), 'text/plain; charset=iso-8859-1');
        Assert::same($response->takeBody()->read(100), 'A&amp;B');
        Assert::same($renderer->stream('index')->headers->get('Content-Type'), 'text/html; charset=iso-8859-1');
        Assert::same($renderer->render('data.json.twig')->headers->get('Content-Type'), 'application/json');
    }

    public static function letsTheHandlerOverrideHeadersBeforeReadingTheStream(): void
    {
        $twig = new Environment(new ArrayLoader(['feed.xml.twig' => '<rss/>']), ['use_yield' => true]);
        $renderer = new Renderer($twig);
        $response = $renderer->stream('feed.xml.twig')
            ->withHeader('Content-Type', 'application/rss+xml')
            ->withHeader('Cache-Control', 'no-store')
        ;

        Assert::same($response->headers->all('Content-Type'), ['application/rss+xml']);
        Assert::same($response->headers->get('Cache-Control'), 'no-store');
        $body = $response->takeBody();
        Assert::false($body->isBuffered);
        Assert::same($body->read(100), '<rss/>');
        $body->close();
    }

    public static function loadsTheTemplateBeforeReturningAStreamingResponse(): void
    {
        $renderer = new Renderer(new Environment(new ArrayLoader()));

        Expect::exception(LoaderError::class);
        $renderer->stream('missing');
    }

    public static function compilesTheTemplateBeforeReturningAStreamingResponse(): void
    {
        $renderer = new Renderer(new Environment(new ArrayLoader(['broken' => '{% if %}'])));

        Expect::exception(SyntaxError::class);
        $renderer->stream('broken');
    }

    public static function reportsBufferedRenderingErrorsToTheHandler(): void
    {
        $twig = new Environment(new ArrayLoader(['page' => '{{ missing }}']), ['strict_variables' => true]);

        Expect::exception(RuntimeError::class);
        new Renderer($twig)->render('page');
    }

    public static function reportsStreamedRenderingErrorsOnRead(): void
    {
        $twig = new Environment(new ArrayLoader(['page' => '{{ missing }}']), ['strict_variables' => true]);
        $response = new Renderer($twig)->stream('page');

        Expect::exception(ReadFailed::class);
        $response->takeBody()->read(100);
    }

    public static function preservesCancellationDuringBufferedRendering(): void
    {
        async(static function (Group $group) {
            $twig = new Environment(new ArrayLoader(['page' => '{{ cancel() }}']));
            $twig->addFunction(new TwigFunction('cancel', static function () use ($group) {
                $group->cancelChildren();
                throwIfCancelled();
            }));
            $renderer = new Renderer($twig);
            $task = $group->task(static fn() => $renderer->render('page'));

            Expect::exception(TaskCancelled::class);
            $task->await();
        });
    }
}
