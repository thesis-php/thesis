<?php
declare(strict_types=1);

use Thesis\Async\Event\{TaskEvent, TaskCreated};
use Thesis\Async\Internal\{Task, Suspension};
use Thesis\Dispatcher;
use function Thesis\Async\{async, observe};

require __DIR__.'/common.php';
for ($round=0;$round<$count;++$round) {
    $id=0;
    $events=[];
    $dispatcher=new Dispatcher([static function(TaskEvent $event) use (&$id,&$events) {
        if ($event instanceof TaskCreated && $event->label==='resume probe') {
            $id=$event->taskId;
        }
        if ($event->taskId===$id) {
            $events[]=(new ReflectionClass($event))->getShortName();
        }
    }]);
    $calls=0;
    $result=observe($dispatcher,static function() use (&$calls) {
        return async(static function() use (&$calls) {
            if (++$calls===3) return 7;
            $wait=new Suspension();
            check($wait->wake());
            Task::current()->park($wait);
            return null;
        }, label:'resume probe');
    });
    check($result===7 && $events===['TaskCreated','TaskStarted','TaskSuspended','TaskResumed','TaskSuspended','TaskResumed','TaskBodyEnded','TaskEnded']);
}
emit(compact('events'));
