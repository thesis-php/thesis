<?php

declare(strict_types=1);

namespace Thesis\Http;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Thesis\Http\Server\Request;
use Thesis\Http\Server\Response;
use function Thesis\Time\ms;

#[Test]
#[Covers(Cookies::class)]
#[Covers(SetCookie::class)]
final class CookiesTest
{
    public function readsRepeatedNamesAndPreservesRawValues(): void
    {
        $request = new Request('test', 'GET', '/', ['Cookie' => ['theme=a+b%20=; empty=; broken', 'Theme=x; theme=b']]);

        Assert::same($request->cookies->get('theme'), 'a+b%20=');
        Assert::same($request->cookies->all('theme'), ['a+b%20=', 'b']);
        Assert::same($request->cookies->get('empty'), '');
        Assert::true($request->cookies->has('empty'));
        Assert::false($request->cookies->has('Empty'));
        Assert::null($request->cookies->get('broken'));
        Assert::same($request->cookies->all('missing'), []);
    }

    public function appendsSetAndExpiryLines(): void
    {
        $response = Response::seeOther('/settings')->withAddedCookie(new SetCookie('theme', 'dark'));
        $expired = $response->withAddedCookie(SetCookie::expire('session', path: '/admin', domain: 'example.org'));

        Assert::same($response->headers->all('set-cookie'), ['theme=dark; Path=/; Secure; HttpOnly; SameSite=Lax']);
        Assert::same($expired->headers->all('set-cookie'), [
            'theme=dark; Path=/; Secure; HttpOnly; SameSite=Lax',
            'session=; Path=/admin; Domain=example.org; Max-Age=0; Secure; HttpOnly; SameSite=Lax',
        ]);
    }

    public function formatsCustomAttributes(): void
    {
        $cookie = new SetCookie('a', '', maxAge: ms(500), secure: false, httpOnly: false, sameSite: SameSite::Strict);
        Assert::same($cookie->toString(), 'a=; Path=/; Max-Age=1; SameSite=Strict');
    }

    public function rejectsInvalidCookieAttributes(): void
    {
        Assert::instanceOf(thrown(static fn() => new SetCookie('bad name', 'x')), \ValueError::class);
        Assert::instanceOf(thrown(static fn() => new SetCookie('name', 'x;y')), \ValueError::class);
        Assert::instanceOf(thrown(static fn() => new SetCookie('name', 'x', path: '/; Domain=other')), \ValueError::class);
        Assert::instanceOf(thrown(static fn() => SetCookie::expire('name', domain: 'a;b')), \ValueError::class);
        Assert::instanceOf(thrown(static fn() => new SetCookie('name', 'x', secure: false, sameSite: SameSite::None)), \ValueError::class);
    }
}
