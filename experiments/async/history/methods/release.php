<?php
declare(strict_types=1);
use Thesis\Async\Group;
use function Thesis\Async\{async,checkpoint};
require __DIR__.'/common.php';
final class Result
{
    public function __construct(private array &$events,private int $i) {}
    public function __destruct()
    {
        $this->events[] = 'released '.$this->i.' in '.(Fiber::getCurrent() === null ? 'main' : 'fiber');
    }
}
$events = [];
async(static function (Group $owner) use (&$events) {
    for ($i=0;$i<3;++$i) {
        $owner->task(static function () use (&$events,$i) {
            $events[]='start '.$i;
            return new Result($events, $i);
        });
    }
    checkpoint();
});
emit(['events'=>$events]);
