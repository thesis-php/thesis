<?php

declare(strict_types=1);

namespace Thesis\AsyncX\Internal;

use Testo\Assert;
use Testo\Test;

#[Test]
final class ResumeOnceTest
{
    public function oldCallbackCannotResumeTheNextWait(): void
    {
        /** @var \Fiber<mixed, null, mixed, void> $fiber */
        $fiber = new \Fiber(static function () {
            \Fiber::suspend();
            \Fiber::suspend();
        });
        $fiber->start();

        $first = resumeOnce($fiber);
        $first();
        $second = resumeOnce($fiber);
        $first();
        Assert::true($fiber->isSuspended());

        $second();
        Assert::true($fiber->isTerminated());
    }
}
