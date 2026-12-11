<?php

declare(strict_types=1);

namespace Thesis\Http;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use function Thesis\Time\ms;

#[Test]
#[Covers(Cookies::class)]
#[Covers(SetCookie::class)]
final class CookiesTest
{
    public function readsRepeatedNamesAndPreservesRawValues(): void
    {
        $cookies = new Cookies(new Headers(['Cookie' => ['theme=a+b%20=; empty=; broken', 'Theme=x; theme=b']]));

        Assert::same($cookies->get('theme'), 'a+b%20=');
        Assert::same($cookies->all('theme'), ['a+b%20=', 'b']);
        Assert::same($cookies->get('empty'), '');
        Assert::true($cookies->has('empty'));
        Assert::false($cookies->has('Empty'));
        Assert::null($cookies->get('broken'));
        Assert::same($cookies->all('missing'), []);
    }

    public function formatsCustomAttributes(): void
    {
        Assert::same(new SetCookie('theme', 'dark')->toString(), 'theme=dark; Path=/; Secure; HttpOnly; SameSite=Lax');
        $expired = SetCookie::expire('session', path: '/admin', domain: 'example.org');
        Assert::same($expired->toString(), 'session=; Path=/admin; Domain=example.org; Max-Age=0; Secure; HttpOnly; SameSite=Lax');
        $cookie = new SetCookie('a', '', maxAge: ms(500), secure: false, httpOnly: false, sameSite: SameSite::Strict);
        Assert::same($cookie->toString(), 'a=; Path=/; Max-Age=1; SameSite=Strict');
        $past = new SetCookie('a', '', maxAge: ms(-1100));
        Assert::same($past->toString(), 'a=; Path=/; Max-Age=0; Secure; HttpOnly; SameSite=Lax');
    }

    public function rejectsInvalidCookieAttributes(): void
    {
        Assert::notNull(failure(static fn() => new SetCookie('bad name', 'x')));
        Assert::notNull(failure(static fn() => new SetCookie('name', 'x;y')));
        Assert::notNull(failure(static fn() => new SetCookie('name', 'x', path: '/; Domain=other')));
        Assert::notNull(failure(static fn() => SetCookie::expire('name', domain: 'a;b')));
        Assert::notNull(failure(static fn() => new SetCookie('name', 'x', secure: false, sameSite: SameSite::None)));
    }
}
