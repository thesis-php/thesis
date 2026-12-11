<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Middleware;

use Testo\Assert;
use Testo\Data\DataProvider;
use Testo\Test;
use Thesis\Http\Client\Request;
use Thesis\Http\Client\Response;

#[Test]
final class FollowRedirectsTest
{
    /**
     * @param int<100, 999> $status
     * @param non-empty-string $method
     */
    #[DataProvider('transitions')]
    public function followsOnlySupportedTransitions(int $status, string $method, ?string $next): void
    {
        $calls = [];
        $pipeline = Pipeline::wrap(static function (Request $request) use ($status, &$calls) {
            $calls[] = [$request->method, $request->uri->toRawString(), $request->headers->get('x-original')];

            return new Response($status, ['Location' => '/next#section']);
        }, [new FollowRedirects(1)]);
        $pipeline(new Request($method, 'http://example.test/', ['X-Original' => 'yes']));
        $expected = [[$method, 'http://example.test/', 'yes']];

        if ($next !== null) {
            $expected[] = [$next, 'http://example.test/next', 'yes'];
        }
        Assert::same($calls, $expected);
    }

    /**
     * @return iterable<string, array{int<100,999>, non-empty-string, ?non-empty-string}>
     */
    public static function transitions(): iterable
    {
        foreach ([301, 302, 303, 307, 308, 300, 304] as $status) {
            foreach (['POST', 'PUT', 'HEAD'] as $method) {
                $next = match ($status) {
                    301, 302 => $method === 'POST' ? 'GET' : $method,
                    303 => $method === 'HEAD' ? 'HEAD' : 'GET',
                    307, 308 => $method,
                    default => null,
                };
                yield "{$status} {$method}" => [$status, $method, $next];
            }
        }
    }

    public function returnsTheOriginalResponseForAnUnusableLocation(): void
    {
        $request = new Request('GET', 'https://example.test/');

        foreach ([[], ['Location' => ''], ['Location' => ['/a', '/b']], ['Location' => 'ftp://example.test/file'],
            ['Location' => 'http://example.test/'], ['Location' => 'https://name@example.org/'],
            ['Location' => 'https://example.org:65536/'], ['Location' => 'https://[']] as $headers) {
            $redirect = new Response(302, $headers);
            $calls = 0;
            $pipeline = Pipeline::wrap(static function () use (&$calls, $redirect) {
                ++$calls;

                return $redirect;
            }, [new FollowRedirects(1)]);
            Assert::same($pipeline($request), $redirect);
            Assert::same($calls, 1);
        }
    }

    public function retainsApplicationHeadersOnlyForTheSameSchemeHostAndEffectivePort(): void
    {
        foreach ([
            ['http://example.org', 'http://example.org:80/end', true],
            ['https://example.org:443', 'https://example.org/end', true],
            ['https://example.org:444', 'https://example.org/end', false],
            ['http://example.org:443', 'https://example.org:443/end', false],
            ['https://example.org', 'https://other.org/end', false],
            ['https://example.org:65535', 'https://example.org:65535/end', true],
        ] as [$start, $end, $sameOrigin]) {
            $pipeline = Pipeline::wrap(static fn(Request $request) => $request->uri->getRawPath() === '/end'
                ? new Response(200, $request->headers)
                : new Response(307, ['Location' => $end]), [new FollowRedirects(1)]);
            $response = $pipeline(new Request('GET', $start, ['X-Session' => 'yes']));
            Assert::same($response->status, 200);
            Assert::same($response->headers->has('x-session'), $sameOrigin);
        }
    }
}
