<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Middleware;

use Thesis\Http\Client\Middleware;
use Thesis\Http\Client\Request;
use Thesis\Http\Client\Response;
use Thesis\Http\Method;
use Uri\InvalidUriException;
use Uri\Rfc3986\Uri;
use const Thesis\Http\EMPTY_HEADERS;

/**
 * @api
 */
final readonly class FollowRedirects implements Middleware
{
    /**
     * @param non-negative-int $limit maximum number of transitions per call
     */
    public function __construct(
        private int $limit = 10,
    ) {}

    public function handle(Request $request, Pipeline $pipeline): Response
    {
        for ($count = 0;; ++$count) {
            $response = $pipeline->proceed($request);

            if ($count >= $this->limit || !\in_array($response->status, [301, 302, 303, 307, 308], strict: true)) {
                return $response;
            }

            $locations = $response->headers->all('location');

            if (\count($locations) !== 1 || $locations[0] === '') {
                return $response;
            }

            try {
                $uri = $request->uri->resolve($locations[0])->withFragment(null);
            } catch (InvalidUriException) {
                return $response;
            }

            if (!\in_array($uri->getScheme(), ['http', 'https'], strict: true)
                || \in_array($uri->getHost(), [null, ''], strict: true)
                || $uri->getRawUserInfo() !== null || $uri->getPort() > 65535
                || ($request->uri->getScheme() === 'https' && $uri->getScheme() === 'http')
            ) {
                return $response;
            }

            $headers = self::origin($request->uri) === self::origin($uri) ? $request->headers : EMPTY_HEADERS;
            $get = ($response->status === 303 && $request->method !== Method::HEAD)
                || (\in_array($response->status, [301, 302], strict: true) && $request->method === Method::POST);

            if ($get) {
                $request = new Request(Method::GET, $uri, $headers->without(
                    'content-range',
                    'content-disposition',
                    'content-type',
                    'content-encoding',
                    'content-language',
                    'content-location',
                    'content-digest',
                    'repr-digest',
                    'expect',
                    'trailer',
                ));
            } else {
                $replay = $request->tryReplay();

                if ($replay === null) {
                    return $response;
                }

                $request = $replay->withUri($uri)->withHeaders($headers);
            }

            $response->body->close();
        }
    }

    /**
     * @return array{?string, ?string, int}
     */
    private static function origin(Uri $uri): array
    {
        $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);

        return [$uri->getScheme(), $uri->getHost(), $port];
    }
}
