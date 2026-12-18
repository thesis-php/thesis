<!-- #region title -->
# Thesis Twig
<!-- #endregion title -->

<!-- #region description -->
Renders Twig templates as buffered or streamed HTTP responses.
<!-- #endregion description -->

<!-- #region badges -->
[![PHP](https://img.shields.io/packagist/dependency-v/thesis/twig/php)](https://packagist.org/packages/thesis/twig)
[![Release](https://img.shields.io/github/v/release/thesis-php/twig)](https://github.com/thesis-php/twig/releases)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/thesis-php/twig/blob/main/LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-brightgreen)](https://github.com/thesis-php/thesis/blob/main/phpstan.neon)
[![Coverage](https://img.shields.io/codecov/c/github/thesis-php/thesis/main?component=twig)](https://app.codecov.io/gh/thesis-php/thesis/tree/main/packages/twig/src)
[![Mutation score](https://img.shields.io/endpoint?url=https%3A%2F%2Fbadge-api.stryker-mutator.io%2Fgithub.com%2Fthesis-php%2Fthesis%2Fmain%3Fmodule%3Dtwig)](https://dashboard.stryker-mutator.io/reports/github.com/thesis-php/thesis/main?module=twig)
<!-- #endregion badges -->

<!-- #region repository -->
[Documentation](https://thesis-php.github.io/thesis/twig/)

> This read-only repository mirrors
> [`packages/twig`](https://github.com/thesis-php/thesis/tree/main/packages/twig).
> Open issues and pull requests in the [thesis-php/thesis](https://github.com/thesis-php/thesis) monorepo.
>
> [Report a bug](https://github.com/thesis-php/thesis/issues/new?template=bug.yml) · [Request a feature](https://github.com/thesis-php/thesis/issues/new?template=feature.yml) · [Changelog](CHANGELOG.md)
> · [Contributing](CONTRIBUTING.md)
<!-- #endregion repository -->

Use `Renderer::render()` for a complete response or `Renderer::stream()` to render as the server reads.
Both return a `Thesis\Http\Server\Response` with a `Content-Type` based on the template name.

```php
return $renderer->render('profile.html.twig', ['user' => $user]);
```

## Installation

The bridge installs [Twig](https://twig.symfony.com/doc/3.x/api.html) and `thesis/http-server`.

```shell
composer require thesis/twig
```

If you already use the server and only need buffered pages, you can
[use Twig directly](#without-the-bridge).

## Setup

Create one renderer per worker with your Twig environment.

```php
use Thesis\Twig\Renderer;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

$twig = new Environment(
    loader: new FilesystemLoader(__DIR__ . '/templates'),
    options: ['autoescape' => 'name', 'use_yield' => true],
);

$renderer = new Renderer($twig);
```

Both methods accept a template name or a template loaded by the same environment.
The filesystem loader reads files synchronously. You can load frequently used templates at startup
with `$twig->load('report.html.twig')`. Includes and parent templates can still load on first use.

Both methods default to status 200. Pass `status` to change the response code.

```php
use Thesis\Http\Status;

return $renderer->render('404.html.twig', status: Status::NOT_FOUND);
```

## Content type

The renderer removes a trailing `.twig` from the loaded template name and looks up the remaining extension.
Missing and unknown extensions default to `text/html`. For `text/*` types, the renderer adds the charset
from the Twig environment, which defaults to UTF-8.

| Template | Default `Content-Type` |
| --- | --- |
| `index.html.twig` or `index.twig` | `text/html; charset=utf-8` |
| `robots.txt.twig` | `text/plain; charset=utf-8` |
| `theme.css.twig` | `text/css; charset=utf-8` |
| `sitemap.xml.twig` | `application/xml` |
| `data.json.twig` | `application/json` |

Use `withHeader()` on either response to override the media type or set other headers.

```php
return $renderer->stream('feed.xml.twig', ['items' => $items])
    ->withHeader('Content-Type', 'application/rss+xml')
    ->withHeader('Cache-Control', 'no-store')
;
```

Twig handles [escaping](https://twig.symfony.com/doc/3.x/api.html#environment-options) separately.
The setup above uses `autoescape: 'name'` so Twig chooses an escaping strategy by filename.
For example, Twig leaves plain text in `.txt.twig` unescaped. Changing a response header leaves the output unchanged.

## Streaming

For a long report, `stream()` loads the template immediately and starts rendering on the first read.

```php
return $renderer->stream('report.html.twig', ['rows' => $rows]);
```

Twig produces small fragments, often several per table cell. The bridge combines them until it has at least
8192 bytes, receives an empty string or reaches the end of the template.
Pass `chunkSize: 4096` to make output available sooner.

A single fragment can exceed the threshold. The HTTP reader can split it across reads.
Closing the body early discards the remaining output without rendering the rest of the page.

If you only need the body, the standalone `Thesis\Twig\stream()` function takes a loaded template
and returns `Thesis\Http\BodyReader\Chunks`.

```php
use function Thesis\Twig\stream;

$template = $twig->load('report.html.twig');
$body = stream($template, ['rows' => $rows], chunkSize: 4096);
```

## Early output

With `use_yield` enabled, place Twig's built-in [`{% flush %}`](https://twig.symfony.com/doc/3.x/tags/flush.html)
after the heading. The reader can then get the heading before Twig starts rendering the rows.

```twig
<!DOCTYPE html>
<title>Report</title>
<h1>Report</h1>
{% flush %}
<table>
  {% for row in rows %}
    <tr><td>{{ row.id }}</td><td>{{ row.message }}</td></tr>
  {% endfor %}
</table>
```

Twig signals the tag by yielding an empty string. An empty value such as `{{ name }}` with `name = ''`
can therefore end a chunk early too. This changes only how the reader receives the HTML.
Consecutive flushes produce no empty reads. Compression, the server and proxies can buffer the bytes further.

Without `use_yield`, the tag only calls PHP's [`flush()`](https://www.php.net/flush).
That call cannot flush the HTTP body buffer.

## Without the bridge

In an existing Thesis HTTP server application, install Twig and create the environment as in [Setup](#setup).
For HTML, skip the renderer and pass Twig's output to `Response::html()`.

```shell
composer require twig/twig
```

```php
use Thesis\Http\Server\Response;

$html = $twig->render('profile.html.twig', ['user' => $user]);

return Response::html($html);
```

## Errors

Both renderer methods report errors loading or compiling the requested template to the handler.
`render()` also reports rendering errors there, so the handler can still choose an error response.

With `stream()`, a template error during a read closes the body and raises `Thesis\Io\ReadFailed` with
the cause as its previous exception. The server may already have sent the headers.
The bridge propagates task cancellation unchanged in both modes.

## Fiber safety

Pass request data in the context array on each call. Twig caches
[extension globals](https://twig.symfony.com/doc/3.x/advanced.html#globals) across requests.
Use [`use_yield`](https://twig.symfony.com/doc/3.x/api.html#environment-options) with compatible extensions
so that output goes through the template iterator. Fetch data before rendering where practical.
Streaming limits how far the reader advances the template. CPU work still runs on the event loop.
