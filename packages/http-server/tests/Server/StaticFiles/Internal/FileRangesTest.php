<?php

declare(strict_types=1);

namespace Thesis\Http\Server\StaticFiles\Internal;

use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(FileRanges::class)]
final class FileRangesTest
{
    /**
     * @param list<array{int, int}>|null $expected
     */
    #[DataProvider('fields')]
    public function parsesByteRanges(string $field, int $size, ?array $expected): void
    {
        Assert::same(FileRanges::parse($field, $size), $expected);
    }

    /**
     * @return iterable<string, array{string, int, list<array{int, int}>|null}>
     */
    public static function fields(): iterable
    {
        yield 'unit includes equals' => ['bytes:0-1', 8, null];
        yield 'empty members' => ['bytes= , , ', 8, null];
        yield 'spaces around a member' => ['BYTES=  1-1 ,', 8, [[1, 1]]];
        yield 'no bounds' => ['bytes=-', 8, null];
        yield 'suffix larger than file' => ['bytes=-9', 8, [[0, 7]]];
        yield 'zero suffix' => ['bytes=-0', 8, []];
        yield 'suffix on an empty file' => ['bytes=-001', 0, null];
        yield 'zero suffix on an empty file' => ['bytes=-00', 0, []];
        yield 'explicit range on an empty file' => ['bytes=0-1', 0, []];
        yield 'invalid suffix on an empty file' => ['bytes=-1x', 0, null];
        yield 'partial match at the end' => ['bytes=x0-1', 8, null];
        yield 'partial match at the start' => ['bytes=0-1x', 8, null];
        yield 'smaller end with fewer digits' => ['bytes=10-9', 20, null];
        yield 'smaller end with equal digits' => ['bytes=12-11', 20, null];
        yield 'end has leading zeroes' => ['bytes=12-0012', 20, [[12, 12]]];
        yield 'smaller padded end' => ['bytes=12-0001', 20, null];
        yield 'start has leading zeroes' => ['bytes=0012-13', 20, [[12, 13]]];
        yield 'larger end starts with a smaller digit' => ['bytes=9-10', 20, [[9, 10]]];
        yield 'skip an unsatisfiable first member' => ['bytes=9-,4-4', 8, [[4, 4]]];
        yield 'separate ranges keep request order' => ['bytes=6-6,1-2,4-4', 8, [[6, 6], [1, 2], [4, 4]]];
        yield 'bridge two earlier ranges' => ['bytes=6-6,1-2,3-5', 8, [[1, 6]]];
        yield 'merge only with second range' => ['bytes=0-0,6-6,5-5', 8, [[0, 0], [5, 6]]];
        yield 'suffix outside the integer range' => ['bytes=-9999999999999999999999999', 8, [[0, 7]]];
        yield 'merged range keeps its first position' => ['bytes=6-6,0-0,5-5', 8, [[5, 6], [0, 0]]];
        yield 'sixteen members' => ['bytes=' . str_repeat('0-0,', 15) . '0-0', 8, [[0, 0]]];
        yield 'seventeen members' => ['bytes=' . str_repeat('0-0,', 16) . '0-0', 8, null];
    }
}
