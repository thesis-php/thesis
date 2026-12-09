# Getting started with async

## Structured concurrency

Imagine a PHP request that needs a customer's profile and their recent orders. With two ordinary blocking calls,
PHP waits for the profile before it asks for the orders. The requests are independent, so their waits could overlap.
That is where concurrency helps.

If you start both operations together, you still need to know when the request can finish.
What if the client disconnects while the orders are loading? Who stops that work?

Structured concurrency gives those operations a common owner. The task handling the request can start a **child task**
for each operation. The parent waits for its children before it finishes. Cancelling the parent also cancels its
children. That lets the caller treat the whole request as one operation, however many tasks it uses internally.

## Calling async

Start with a single task. Pass a function to `async()`. That function is the **body** of the task.

```php
use function Thesis\Async\async;

$message = async(static function () {
    return 'Hello';
});

echo $message, "\n"; // Hello
```

From the caller's point of view, this is a synchronous call. PHP runs the line with `echo` only after the task
has finished. At that point `$message` already holds the string returned by the body. There is nothing left
for the caller to wait for.

## Inside the body

The body runs in a PHP fiber. A fiber lets the body pause in the middle of a call and later resume at the same place.
For example, `delay()` pauses the current task for a given duration.

```php
use function Thesis\Async\{async, delay};
use function Thesis\Time\ms;

$message = async(static function () {
    delay(ms(50));

    return 'Hello';
});

echo $message, "\n"; // Hello, after the delay
```

Follow this from the inside first. The body calls `delay()`, resumes when the timer is ready, then returns the string.
While the body is paused, the event loop can run other tasks. From the outside, the caller still waits at `async()`.

The statements in the body run in the order you wrote them. Two delays in a row still take turns.
An ordinary blocking call such as `sleep()` also keeps the event loop waiting. To let other tasks run during a wait,
use an operation that can suspend the task, such as `delay()`.

## Child tasks

Now give the event loop two things to do. A task body can accept a `Group` argument.
Call `$group->task()` once for each piece of work you want to start. Each call returns a `Task` you can await later.

```php
use Thesis\Async\Group;
use function Thesis\Async\{async, delay};
use function Thesis\Time\ms;

$names = async(static function (Group $group) {
    $profile = $group->task(static function () {
        delay(ms(50));
        return 'Profile';
    });
    $orders = $group->task(static function () {
        delay(ms(50));
        return 'Orders';
    });

    return [$profile->await(), $orders->await()];
});

echo implode(' and ', $names), "\n"; // Profile and Orders
```

Here the delays stand in for two network requests. Both children have been started by the time the parent calls
`$profile->await()`. While the profile task waits, the orders task can begin its own wait.
Each `await()` gives the parent the value returned by that child's body.

Await a child when you need its result. Even if you leave out the `await()` calls, the parent still owns both children.
Its body can return while they are running. The parent task finishes only after they finish too.

## Daemons

Some work is useful only while other work is in progress. Suppose you want to print a status message every second
while a job runs. An ordinary child that repeats forever would keep the parent waiting forever.
Start the status reporter with `$group->daemon()` so the group can stop it when the job is done.

```php
use Thesis\Async\Group;
use function Thesis\Async\{async, delay};
use function Thesis\Time\{ms, sec};

async(static function (Group $group) {
    $group->daemon(static function () {
        try {
            while (true) {
                echo "Working...\n";
                delay(sec(1));
            }
        } finally {
            echo "Reporter stopped\n";
        }
    });

    delay(ms(50)); // The job runs here.
});

echo "Done\n";
```

The reporter prints while the parent's body is waiting. Once that body and all ordinary children have finished,
the group cancels its remaining daemons. Cancellation interrupts the reporter's delay and its `finally` block runs.
By the time the caller prints `Done`, the reporter has already printed `Reporter stopped`.

[Tasks and groups API reference](/async/tasks-and-groups/)
