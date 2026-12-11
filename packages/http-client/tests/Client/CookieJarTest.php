<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

use Testo\Assert;
use Testo\Test;
use Thesis\Http\Client\Middleware\CookieJar;
use Thesis\Http\Client\Middleware\FollowRedirects;
use Thesis\Http\Client\Middleware\Internal\StoredCookie;
use Thesis\Http\Client\Middleware\Pipeline;

#[Test]
final class CookieJarTest
{
    public function keepsSeparateCookiesForEachHostAndPath(): void
    {
        $jar = new CookieJar();
        $send = Pipeline::wrap(static function (Request $request) {
            $value = $request->headers->get('set');

            return $value === null
                ? new Response(200, $request->headers)
                : new Response(200, ['Set-Cookie' => $value]);
        }, [$jar]);
        $first = new Request('GET', 'http://one.example.org/ab');
        $second = new Request('GET', 'http://two.example.org/ab');
        $send($first->withHeader('set', 'id=one; Path=/'));
        $send($second->withHeader('set', 'id=two; Path=/'));
        $send($first->withHeader('set', 'b=path; Path=/a'));
        $send($first->withHeader('set', 'ab=root; Path=/'));

        Assert::same($send($first)->headers->get('cookie'), 'id=one; ab=root');
        Assert::same($send($second)->headers->get('cookie'), 'id=two');
        $folder = $first->withUri('http://one.example.org/a');
        Assert::same($send($folder)->headers->get('cookie'), 'b=path; id=one; ab=root');
    }

    public function selectsCookiesForEveryRedirect(): void
    {
        $send = Pipeline::wrap(static function (Request $request) {
            if ($request->uri->getRawPath() === '/login') {
                return new Response(303, [
                    'Location' => '/account',
                    'Set-Cookie' => ['session=one; Secure', 'shared=two; Domain=.example.co.uk', 'bad=1; Domain=co.uk'],
                ]);
            }

            if ($request->uri->getRawPath() === '/account') {
                Assert::same($request->headers->get('cookie'), 'session=one; shared=two');

                return new Response(302, ['Location' => 'https://other.example.co.uk/done']);
            }

            return new Response(200, ['Seen' => $request->headers->get('cookie') ?? '']);
        }, [new FollowRedirects(), new CookieJar()]);

        Assert::same($send(new Request('POST', 'https://example.co.uk/login'))->headers->get('seen'), 'shared=two');
        Assert::same($send(new Request('GET', 'http://example.co.uk/done'))->headers->get('seen'), 'shared=two');
    }

    public function storesCookiesByNameDomainAndPath(): void
    {
        $jar = new CookieJar();
        $set = Pipeline::wrap(static fn() => new Response(200, ['Set-Cookie' => [
            'id=root; Path=/', 'id=folder', 'id=updated', 'old=1; Expires=Wed, 09 Jun 2021 10:18:14 GMT',
            'keep=1; Max-Age=60; Expires=Wed, 09 Jun 2021 10:18:14 GMT', 'old=2; Max-Age=0',
            'foreign=1; Domain=other.org', 'bad=1; Domain=github.io',
        ]]), [$jar]);
        $set(new Request('GET', 'https://app.github.io/a/login'));
        $read = Pipeline::wrap(static fn(Request $request) => new Response(200, [
            'Seen' => $request->headers->get('cookie') ?? '',
        ]), [$jar]);
        $uri = 'https://app.github.io/a';
        Assert::same($read(new Request('GET', $uri))->headers->get('seen'), 'id=updated; keep=1; id=root');
        Assert::same($read(new Request('GET', $uri . 'bc'))->headers->get('seen'), 'id=root');
        Assert::same($read(new Request('GET', $uri, ['Cookie' => 'manual=1']))->headers->get('seen'), 'manual=1');
        Assert::same($read(new Request('GET', 'https://other.github.io/a'))->headers->get('seen'), '');
        $delete = Pipeline::wrap(static fn() => new Response(200, ['Set-Cookie' => 'id=; Max-Age=0; Path=/a']), [$jar]);
        $delete(new Request('GET', $uri));
        Assert::same($read(new Request('GET', $uri))->headers->get('seen'), 'keep=1; id=root');
    }

    public function protectsSecureCookiesAndEvictsTheOldest(): void
    {
        $jar = new CookieJar(capacity: 2);
        $write = static fn(string ...$lines) => Pipeline::wrap(
            handler: static fn() => new Response(200, ['Set-Cookie' => array_values($lines)]),
            middleware: [$jar],
        );
        $read = Pipeline::wrap(static fn(Request $request) => new Response(200, [
            'Seen' => $request->headers->get('cookie') ?? '',
        ]), [$jar]);
        $secure = new Request('GET', 'https://example.org/');
        $plain = new Request('GET', 'http://example.org/');
        $write('__Host-id=login; Secure; Path=/', 'key=good; Secure')($secure);
        $write('key=; Max-Age=0', '__Host-id=no; Secure; Path=/')($plain);
        Assert::same($read($secure)->headers->get('seen'), '__Host-id=login; key=good');
        Assert::same($read($plain)->headers->get('seen'), '');
        $write('key=replaced; Secure', 'new=1', '__Secure-bad=1', '__Host-bad=1; Secure', 'a=b,c')($secure);
        Assert::same($read($secure)->headers->get('seen'), 'key=replaced; new=1');
    }

    public function evictsExpiredCookiesBeforeLiveCookiesWhenTheResponseArrives(): void
    {
        $jar = new CookieJar(capacity: 2);
        $request = new Request('GET', 'https://example.org/');
        $seed = Pipeline::wrap(
            handler: static fn() => new Response(200, ['Set-Cookie' => ['keep=1', 'short=1; Max-Age=1']]),
            middleware: [$jar],
        );
        $slow = Pipeline::wrap(
            handler: static function () use ($seed, $request) {
                $seed($request);
                sleep(1);

                return new Response(200, ['Set-Cookie' => 'new=1']);
            },
            middleware: [$jar],
        );
        $slow($request);
        $read = Pipeline::wrap(static fn(Request $next) => new Response(200, $next->headers), [$jar]);
        Assert::same($read($request)->headers->get('cookie'), 'keep=1; new=1');
    }

    public function matchesOnlyDomainsWithinTheRegistryBoundary(): void
    {
        Assert::true(StoredCookie::domainMatches('www.city.kawasaki.jp', 'city.kawasaki.jp'));
        Assert::false(StoredCookie::domainMatches('www.city.kawasaki.jp', 'kawasaki.jp'));
        Assert::false(StoredCookie::domainMatches('www.example.tenant.kawasaki.jp', 'kawasaki.jp'));
    }

    public function discardsAnExpiredCookieBeforeTheNextRequestAndBeforeEviction(): void
    {
        $jar = new CookieJar(capacity: 2);
        $request = new Request('GET', 'https://example.org/');
        $set = static fn(string $line) => Pipeline::wrap(
            handler: static fn() => new Response(200, ['Set-Cookie' => $line]),
            middleware: [$jar],
        )($request);
        $read = Pipeline::wrap(static fn(Request $next) => new Response(200, $next->headers), [$jar]);

        $set('keep=1');
        $set('other=2');
        $set('gone=1; Max-Age=0');
        Assert::same($read($request)->headers->get('cookie'), 'keep=1; other=2');
        $set('short=1; Max-Age=1');
        $set('last=3');
        sleep(1);
        Assert::same($read($request)->headers->get('cookie'), 'last=3');
    }

    public function protectsSecureCookiesAcrossParentAndChildDomains(): void
    {
        $jar = new CookieJar();
        $set = static fn(string $uri, string $line) => Pipeline::wrap(
            handler: static fn() => new Response(200, ['Set-Cookie' => $line]),
            middleware: [$jar],
        )(new Request('GET', $uri));
        $read = Pipeline::wrap(static fn(Request $next) => new Response(200, $next->headers), [$jar]);
        $set('https://example.org', 'parent=one; Secure');
        $set('https://app.example.org', 'child=two; Secure');
        $set('http://app.example.org', 'parent=three');
        $set('http://example.org', 'child=four');
        $set('http://example.org', 'other=five');
        $set('http://example.net', 'parent=six');
        Assert::same($read(new Request('GET', 'http://example.org'))->headers->get('cookie'), 'other=five');
        Assert::null($read(new Request('GET', 'http://app.example.org'))->headers->get('cookie'));
        Assert::same($read(new Request('GET', 'http://example.net'))->headers->get('cookie'), 'parent=six');
    }

    public function checksWildcardSuffixesAndExceptions(): void
    {
        $jar = new CookieJar();
        $set = Pipeline::wrap(static fn() => new Response(204, [
            'Set-Cookie' => ['bad=1; Domain=x.ck', 'ok=1; Domain=www.ck'],
        ]), [$jar]);
        $read = Pipeline::wrap(static fn(Request $request) => new Response(200, [
            'Seen' => $request->headers->get('cookie') ?? '',
        ]), [$jar]);
        $set(new Request('GET', 'https://a.x.ck'));
        $set(new Request('GET', 'https://a.www.ck'));
        Assert::same($read(new Request('GET', 'https://b.x.ck'))->headers->get('seen'), '');
        Assert::same($read(new Request('GET', 'https://b.www.ck'))->headers->get('seen'), 'ok=1');
    }
}
