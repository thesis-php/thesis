<?php

declare(strict_types=1);

namespace Thesis\Http\Client\Internal;

use Testo\Assert;
use Testo\Test;
use Thesis\Http\BodyReader;
use Thesis\Http\Client\Middleware\Pipeline;
use Thesis\Http\Client\Request;
use Thesis\Http\Client\Response;

#[Test]
final class DecodeResponseTest
{
    public function keepsMetadataAndRangeResponsesAsReceived(): void
    {
        foreach ([['HEAD', 200], ['GET', 204], ['GET', 206], ['GET', 304]] as [$method, $status]) {
            $response = new Response($status, ['Content-Encoding' => 'gzip']);
            $pipeline = Pipeline::wrap(static fn() => $response, [new DecodeResponse(10)]);
            Assert::same($pipeline(new Request($method, 'http://example.test')), $response);
        }
    }

    public function decodesTheNegotiatedAliasAndDropsOnlyRepresentationMetadata(): void
    {
        $compressed = gzencode('data');
        \assert($compressed !== false);
        $response = new Response(201, [
            'Content-Encoding' => 'X-GZip', 'Content-Length' => (string) \strlen($compressed), 'X-Tag' => 'a',
        ], new BodyReader\Bytes($compressed));
        $pipeline = Pipeline::wrap(static function (Request $request) use ($response) {
            Assert::same($request->headers->get('accept-encoding'), 'gzip, deflate');

            return $response;
        }, [new DecodeResponse(4)]);
        $decoded = $pipeline(new Request('GET', 'http://example.test'));
        Assert::same($decoded->status, 201);
        Assert::same($decoded->headers->toArray(), ['x-tag' => ['a']]);
        Assert::same($decoded->body->readBytes(), 'data');
    }
}
