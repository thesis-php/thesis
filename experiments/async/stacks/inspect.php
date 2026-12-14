<?php
declare(strict_types=1);

use Thesis\Async\{Deferred, Group};
use Thesis\Async\Internal\Task;
use function Thesis\Async\{async, checkpoint, shield};
require __DIR__.'/common.php';

function snapshot(Task $task): array
{
    $get = static fn($object, $key) => (new ReflectionProperty($object, $key))->getValue($object);
    $children = $get($task, 'children');
    if ($children instanceof Thesis\Async\Internal\Children) {
        $ordinary = $get($children, 'tasks');
        $daemons = $get($children, 'daemons');
    } elseif (property_exists(Task::class, 'daemons')) {
        $ordinary = $children;
        $daemons = $get($task, 'daemons');
    } else {
        $ordinary = $children['tasks'] ?? [];
        $daemons = $children['daemons'] ?? [];
    }
    $state = match (true) {
        $task->isDone => 'done',
        $get($task, 'isBodyFinished') => 'joining children',
        $get($task, 'isShielded') => 'shielded',
        $get($task, 'suspension') !== null => 'waiting',
        default => 'running or ready',
    };
    $result = ['state' => $state];
    if ($state === 'waiting' && property_exists($task, 'workers')) {
        $wait = $get($task, 'suspension');
        $worker = $get($task, 'workers')->get()[$wait];
        check($worker->isSuspended());
        $trace = array_slice((new ReflectionFiber($worker))->getTrace(DEBUG_BACKTRACE_IGNORE_ARGS), 0, 5);
        $result['stack'] = array_map(static fn($f) => ($f['class'] ?? '').($f['type'] ?? '').$f['function'], $trace);
    }
    foreach (['tasks' => $ordinary, 'daemons' => $daemons] as $kind => $group) {
        foreach ($group as $child) {
            check($get($child, 'parent')->get() === $task);
            $result[$kind][] = snapshot($child);
        }
    }
    return $result;
}

$gate = new Deferred();
$cleanup = false;
$root = async(static function (Group $group) use ($gate, &$cleanup) {
    $group->task(static function (Group $branch) use ($gate) {
        $branch->task($gate->await(...));
    });
    $group->daemon(static function () use (&$cleanup) {
        try {
            (new Deferred())->await();
        } finally {
            shield(checkpoint(...));
            $cleanup = true;
        }
    });
    checkpoint();
    checkpoint();
    gc_collect_cycles();
    $before = snapshot($group);
    check($before['tasks'][0]['state'] === 'joining children');
    check($before['tasks'][0]['tasks'][0]['state'] === 'waiting');
    check($before['daemons'][0]['state'] === 'waiting');
    echo json_encode($before, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
    $gate->complete(null);
    return $group;
});
check($cleanup && snapshot($root) === ['state' => 'done']);
echo json_encode(snapshot($root), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
