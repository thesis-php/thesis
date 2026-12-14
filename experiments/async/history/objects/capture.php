<?php
declare(strict_types=1);

use Thesis\Async\{Group, Deferred};
use function Thesis\Async\{async, checkpoint, delay};
use function Thesis\Time\sec;

require __DIR__.'/common.php';
pin(1);
gc_disable();

final class RequestState
{
    private array $items = [];

    public function __construct(int $width)
    {
        for ($i = 0; $i < $width; ++$i) {
            $this->items[] = new stdClass();
        }
    }

    public function wait(string $kind): void
    {
        if ($kind === 'timer') {
            delay(sec(600));
        } else {
            (new Deferred())->await();
        }
    }
}

$kind = $argv[3];
$width = (int) $argv[4];
$ref = null;
async(static function (Group $owner) use ($kind, $count, $width, &$ref) {
    for ($i = 0; $i < $count; ++$i) {
        $state = new RequestState($width);
        $owner->daemon(static fn() => $state->wait($kind));
    }
    $ref = WeakReference::create($state);
    unset($state);
    checkpoint();
    $error = new RuntimeException();
    $first = collect();
    for ($i = 0; $i < 5; ++$i) {
        collect();
        check(!$owner->isCancellation($error));
        $touch = collect();
        check($ref->get() !== null);
        emit(compact('kind', 'width', 'i', 'first', 'touch'));
    }
});
gc_collect_cycles();
check($ref->get() === null);
