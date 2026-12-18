<?php

declare(strict_types=1);

namespace Thesis\Http\Server\StaticFiles\Internal;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;
use Thesis\Http\BodyReader\Internal\OpenedFile;
use function Thesis\exceptionally;

#[Test]
#[Covers(StaticFileCache::class)]
#[Covers(FileVersion::class)]
final class StaticFileCacheTest
{
    public function hashesSmallFilesAndBuildsValidatorsForLargeFiles(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http-cache-');
        \assert($path !== false);

        try {
            $payload = str_repeat('x', 65_536);
            file_put_contents($path, $payload);
            $cache = new StaticFileCache(capacity: 65_537, assetBuildId: 'build');
            $small = $cache->lookup(OpenedFile::open($path));
            Assert::same($small->buffer, $payload);
            Assert::same($small->slice(3, 2)->read(3), 'xx');
            Assert::same($small->etag, '"' . hash('sha256', $payload) . '"');

            file_put_contents($path, 'y', FILE_APPEND);
            $file = OpenedFile::open($path);
            $large = $cache->lookup($file);
            Assert::same($large->file, $file);
            Assert::null($large->buffer);
            Assert::same($large->slice(65_535, 2)->read(3), 'xy');
            Assert::same($large->etag, '"' . hash('sha256', "build\0" . $file->identity) . '"');
            $anonymous = new StaticFileCache(capacity: 0, assetBuildId: null);
            Assert::same(preg_match('/^"[a-f0-9]{32}"$/D', $anonymous->lookup($file)->etag), 1);
        } finally {
            unlink($path);
        }
    }

    public function evictsTheOldestOfOneHundredAndTwentyEightEmptyFiles(): void
    {
        $paths = [];

        try {
            for ($i = 0; $i < 129; ++$i) {
                $path = tempnam(sys_get_temp_dir(), 'http-cache-');
                \assert($path !== false);
                $paths[] = $path;
            }
            sleep(1);
            $cache = new StaticFileCache(capacity: 0, assetBuildId: null);
            $entries = [];

            foreach ($paths as $path) {
                $entries[] = $cache->lookup(OpenedFile::open($path));
            }
            \assert(isset($entries[0], $entries[1]));
            Assert::same($cache->lookup($entries[1]->file), $entries[1]);
            Assert::notSame($cache->lookup($entries[0]->file), $entries[0]);
        } finally {
            foreach ($paths as $path) {
                unlink($path);
            }
        }
    }

    public function retainsRecentlyUsedVersionsUpToTheByteCapacity(): void
    {
        $files = [];

        try {
            foreach (['ab', 'cd', 'ef'] as $bytes) {
                $path = tempnam(sys_get_temp_dir(), 'http-cache-');
                \assert($path !== false);
                $files[] = $path;
                file_put_contents($path, $bytes);
            }
            // The cache admits a regular file only after the second of its last change.
            sleep(1);
            [$first, $second, $third] = array_map(OpenedFile::open(...), $files);
            $cache = new StaticFileCache(capacity: 4, assetBuildId: null);
            $a = $cache->lookup($first);
            $b = $cache->lookup($second);
            Assert::same($a->buffer, 'ab');
            Assert::same($a->etag, '"' . hash('sha256', 'ab') . '"');
            Assert::same($cache->lookup($first), $a);
            $thirdVersion = $cache->lookup($third);
            Assert::same($cache->lookup($first), $a);
            Assert::notSame($cache->lookup($second), $b);
            Assert::notSame($cache->lookup($third), $thirdVersion);

            $exact = new StaticFileCache(capacity: 2, assetBuildId: null);
            $stable = $exact->lookup($first);
            Assert::same($stable->buffer, 'ab');

            do {
                exceptionally(static fn() => touch($files[2]));
                $changed = OpenedFile::open($files[2]);
            } while ($changed->canCache);

            Assert::same($exact->lookup($changed)->buffer, 'ef');
            Assert::same($exact->lookup($first), $stable);
            $small = new StaticFileCache(capacity: 1, assetBuildId: null);
            Assert::null($small->lookup($first)->buffer);
            Assert::same($small->lookup($first)->etag, $a->etag);
        } finally {
            foreach ($files as $path) {
                unlink($path);
            }
        }
    }
}
