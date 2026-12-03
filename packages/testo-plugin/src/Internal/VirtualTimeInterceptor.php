<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin\Internal;

use Testo\Common\Messenger;
use Testo\Core\Context\TestInfo;
use Testo\Core\Context\TestResult;
use Testo\Core\Log\Level;
use Testo\Pipeline\Middleware\TestRunInterceptor;
use function Thesis\Async\randomizeSchedule;
use function Thesis\Async\virtualTime;

/**
 * @internal
 */
final readonly class VirtualTimeInterceptor implements TestRunInterceptor
{
    public const string SEED = 'THESIS_SEED';
    public const string CHANNEL = 'virtual-time';

    public function __construct(
        private Messenger $messenger,
    ) {}

    #[\Override]
    public function runTest(TestInfo $info, callable $next): TestResult
    {
        $seed = self::seed();

        try {
            $result = randomizeSchedule(static fn() => virtualTime(static fn() => $next($info)), $seed);
        } catch (\Throwable $error) {
            $this->tell($seed);

            throw $error;
        }

        if (!$result->status->isSuccessful()) {
            $this->tell($seed);
        }

        return $result;
    }

    private static function seed(): int
    {
        $seed = getenv(self::SEED);

        if ($seed === false || $seed === '') {
            return random_int(0, PHP_INT_MAX);
        }

        $value = filter_var($seed, FILTER_VALIDATE_INT);

        if ($value === false) {
            throw new \ValueError(\sprintf('%s must be an integer, "%s" given.', self::SEED, $seed));
        }

        return $value;
    }

    private function tell(int $seed): void
    {
        $this->messenger->log(
            channel: self::CHANNEL,
            content: \sprintf('Seed %d: replay with %s=%d.', $seed, self::SEED, $seed),
            level: Level::Warning,
        );
    }
}
