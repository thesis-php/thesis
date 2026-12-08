<?php

declare(strict_types=1);

namespace Thesis\Formatter\Internal;

use Testo\Assert;
use Testo\Test;

#[Test]
final class ClosureFrameNameTest
{
    public function cutsClosureOfAnonymousClassWhosePathHasNewline(): void
    {
        Assert::same(
            actual: closureFrameName("{closure:class@anonymous\0/app/a\nb/lib.php:12\$1f::make():15}"),
            expected: '{closure:class@anonymous::make():15}',
        );
    }

    public function cutsClosureOfAnonymousClassWhosePathLooksLikeItsEnd(): void
    {
        Assert::same(
            actual: closureFrameName("{closure:App\\Base@anonymous\0/app/x:7\$ff.php:12\$a::make():15}"),
            expected: '{closure:App\Base@anonymous::make():15}',
        );
    }

    public function dropsNulIfPatternFails(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '1');

        try {
            $name = closureFrameName("{closure:class@anonymous\0/app/lib.php:12\$1f::make():15}");
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        Assert::same($name, '{closure:class@anonymous');
    }
}
