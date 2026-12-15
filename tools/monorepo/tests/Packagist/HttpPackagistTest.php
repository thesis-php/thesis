<?php

declare(strict_types=1);

namespace Thesis\Monorepo\Tests\Packagist;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Monorepo\Internal\MonorepoException;
use Thesis\Monorepo\Internal\Packagist\HttpPackagist;

#[Test]
final readonly class HttpPackagistTest
{
    public static function readsVendorPackageNames(): void
    {
        $names = ['thesis/async', 'thesis/cluster'];

        Assert::same(HttpPackagist::packageNames(['packageNames' => $names]), $names);
    }

    public static function refusesInvalidPackageNames(): void
    {
        Expect::exception(MonorepoException::class);

        HttpPackagist::packageNames(['packageNames' => ['thesis/async', null]]);
    }
}
