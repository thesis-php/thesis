<?php

declare(strict_types=1);

namespace Thesis\Cache;

use Testo\Assert;
use Testo\Test;
use Time\Duration;
use function Thesis\Cache\Tests\thrown;

#[Test]
final class SerializedTest
{
    public function usesTheCallbackFormatForEveryReadAndWrite(): void
    {
        $store = new RecordingCache();
        $cache = new Serialized(
            cache: $store,
            serialize: static fn(bool $value) => $value ? 'yes' : 'no',
            deserialize: static fn(string $bytes) => $bytes === 'yes',
        );

        $cache->set('a', false);
        Assert::same($store->calls, [['set', 'a', 'no', null]]);
        Assert::true($cache->getOrCompute('b', static fn() => true));
        Assert::same($store->encoded, 'yes');

        $store->hit = 'no';
        Assert::false($cache->get('a', true));
        $store->hit = 'yes';
        Assert::true($cache->getOrCompute('b', static fn() => false));
    }

    public function encodesWritesAndDecodesOnlyHits(): void
    {
        $store = new RecordingCache();
        $cache = Serialized::php($store);
        $ttl = Duration::fromMinutes(1);
        $cache->set('a', 42, $ttl);
        $cache->delete('b');
        Assert::same($cache->get('c', 'missing'), 'missing');

        $store->hit = serialize(42);
        Assert::same($cache->get('d'), 42);
        $store->hit = serialize(null);
        Assert::null($cache->get('e', 'missing'));
        Assert::same($store->calls, [
            ['set', 'a', serialize(42), $ttl],
            ['delete', 'b'],
            ['get', 'c', null],
            ['get', 'd', null],
            ['get', 'e', null],
        ]);
    }

    public function computesAndChoosesExpiryBeforeEncoding(): void
    {
        $store = new RecordingCache();
        $cache = Serialized::php($store);
        $original = (object) ['id' => 42];
        $ttl = Duration::fromMinutes(5);
        $value = $cache->getOrCompute(
            key: '42',
            compute: static fn(string $key) => $key === '42' ? $original : throw new \LogicException(),
            ttl: static fn(mixed $value) => $value === $original ? $ttl : null,
        );

        Assert::same($value, $original);
        Assert::same($store->encoded, serialize($original));
        Assert::same($store->duration, $ttl);
        Assert::same($store->calls[0][0] ?? null, 'getOrCompute');
        Assert::same($store->calls[0][1] ?? null, '42');

        $store->hit = serialize(7);
        $hit = $cache->getOrCompute(
            key: '42',
            compute: static fn() => throw new \LogicException(),
            ttl: static fn() => throw new \LogicException(),
        );
        Assert::same($hit, 7);
    }

    public function preservesFixedAndMissingExpiryOnLoad(): void
    {
        $store = new RecordingCache();
        $cache = Serialized::php($store);
        $ttl = Duration::fromNanoseconds(1);

        Assert::same($cache->getOrCompute('a', static fn() => 42, $ttl), 42);
        Assert::same($store->encoded, serialize(42));
        Assert::same($store->duration, $ttl);
        Assert::same($cache->getOrCompute('b', static fn() => 7), 7);
        Assert::same($store->encoded, serialize(7));
        Assert::null($store->duration);
    }

    public function skipsEncodingForNonPositiveExpiry(): void
    {
        $store = new RecordingCache();
        $cache = Serialized::php($store);
        $closure = static fn() => null;
        $zero = Duration::fromSeconds(0);
        $cache->set('a', $closure, $zero);
        Assert::same($store->calls, [['delete', 'a']]);
        Assert::same($cache->getOrCompute('b', static fn() => $closure, static fn() => $zero), $closure);
        Assert::same($store->duration, $zero);
    }

    public function propagatesCallbackFailures(): void
    {
        $store = new RecordingCache();
        $encodeError = new \LogicException();
        $decodeError = new \UnexpectedValueException();
        $cache = new Serialized(
            cache: $store,
            serialize: static fn(string $value) => throw $encodeError,
            deserialize: static fn(string $bytes) => $bytes === 'broken' ? throw $decodeError : $bytes,
        );

        Assert::same(thrown(static fn() => $cache->set('a', 'value')), $encodeError);
        Assert::same($store->calls, []);
        $store->hit = 'broken';
        Assert::same(thrown(static fn() => $cache->get('a')), $decodeError);
        Assert::same(thrown(static fn() => $cache->getOrCompute('a', static fn() => 'value')), $decodeError);
    }

    public function falseIsAHit(): void
    {
        $store = new RecordingCache();
        $store->hit = serialize(false);
        $cache = Serialized::php($store);

        $previous = get_error_handler();
        Assert::false($cache->get('a', true));
        Assert::same(get_error_handler(), $previous);
    }

    public function rejectsTrailingBytesEvenWhenPhpCanRestoreTheValue(): void
    {
        $store = new RecordingCache();
        $store->hit = serialize(42) . 'extra';
        $cache = Serialized::php($store);

        $error = thrown(static fn() => $cache->getOrCompute('a', static fn() => null));
        Assert::instanceOf($error, \UnexpectedValueException::class);
        Assert::null($store->encoded);
    }

    public function aDecodeFailurePreservesTheWarningAndRestoresTheHandler(): void
    {
        $store = new RecordingCache();
        $store->hit = 'broken';
        $cache = Serialized::php($store);

        $previous = get_error_handler();
        $error = thrown(static fn() => $cache->get('a'));
        Assert::same(get_error_handler(), $previous);
        Assert::instanceOf($error, \UnexpectedValueException::class);
        $warning = $error->getPrevious();
        Assert::instanceOf($warning, \ErrorException::class);
        Assert::same($warning->getSeverity(), E_WARNING);
        Assert::same($store->calls, [['get', 'a', null]]);
    }
}
