# Async documentation draft

## Tasks and groups

| Call | Returns | When it returns |
| --- | --- | --- |
| `async($body)` | The body's result | After the task and its children finish |
| `$group->task($body)` | A `Task` for an ordinary child | Once the child is scheduled |
| `$group->daemon($body)` | A `Task` for a background child | Once the child is scheduled |
| `$task->await()` | The task's result | When the task completes successfully |

All three calls that start tasks accept a callable body and an optional non-empty string `$label`.
The body receives its own `Group` and can return a value of any type.

### Completion

A task completes when its body and all its children have finished. It waits for ordinary children even if its body
never calls `await()`. Once its body and ordinary children finish, it cancels any remaining daemons and waits for
their cleanup. The group rejects new children during this shutdown.

Read `$task->isDone` to check for completion without waiting. It is also true after failure or cancellation.
Several callers can await the same task.

### Cancellation

`$task->cancel()` requests cancellation of the task and its descendants.
`$group->cancelChildren()` requests cancellation of its current children, including daemons.
The group owner can continue and start more children.

### Failures

If the body throws, `async()` or `await()` throws its exception. An unhandled child failure also fails the parent.
The direct parent can catch a child's exception if it is already awaiting that child when the failure occurs.
Otherwise the failure requests cancellation of the parent and its other children. Awaiting the child later
still delivers the exception and leaves that cancellation in effect.

Awaiting a cancelled task throws `TaskCancelled`. If the caller itself is cancelled, its wait can throw `Cancelled`.

For a walkthrough with examples, see [Getting started with async](https://thesis-php.dev/guides/getting-started-with-async/).

## Cancellation and timeouts

## Concurrent calls

## Channels

## Synchronization

## Task context

## Loop integration

## Testing

## Diagnostics

## Archived reference

Call `async($body)` to run a group and get the body's result. The call waits for the body and its children
to finish and propagates their failures. Inside the body, use the supplied `Group` to start concurrent tasks:

```php
use Thesis\Async\Group;
use function Thesis\Async\async;

$result = async(static function (Group $group) {
    $first = $group->task(static fn() => fetchFirst());
    $second = $group->task(static fn() => fetchSecond());

    return [$first->await(), $second->await()];
});
```

Let async create and schedule the fibers that use its API. Do not call async from a fiber you create
with `new \Fiber()` or from one managed by another scheduler. This is unsupported and can behave unexpectedly:
for example, a wait can suspend the caller with no one driving the loop to wake it.

Each task receives its own group. A nested `async()` call waits for its group before the caller continues.
If the caller is interrupted, `async()` cancels the group and waits for its cleanup before propagating the interruption.
If cancellation or that wait throws, the new exception escapes immediately. Some descendants may still be running.
When PHP force-closes the calling fiber, attempting to suspend it for cleanup throws `FiberError`.
Use `delay()` to suspend a task. Each child has one handle, which you can share with other callers.
Read `$task->isDone` to check without waiting whether its body and all descendants have finished.
Cloning it throws `Error`. When a wait drives the loop from {main}, timers and streams also get a turn.

Use `$group->daemon($body)` to start background work. It returns a task you can await.
Once the owner's body and all its ordinary children finish, the owner cancels its remaining daemons and waits
for their cleanup. During this shutdown the group rejects new children. Explicitly cancelling the owner cancels
ordinary children and daemons immediately. A daemon can finish early with a result or an error under the usual child task rules.

If the parent is already awaiting a child when it fails, the parent can catch the exception and continue.
Otherwise the failure immediately requests cancellation of the parent and its other children.
Awaiting the child from another task leaves the failure for the parent to handle.
If the parent's body succeeds, the first child failure still unhandled in completion order becomes the parent's failure.

Use `suppressed($error)` to get the other unhandled failures attached to the exception thrown by `await()`.
It returns a list in completion order, or an empty list for an error with no additional failures.
A nested task's error can have its own suppressed failures. When walking them recursively, track visited
exceptions by identity: rethrowing the same objects in different tasks can form a cycle.

Call `$group->cancelChildren()` to request cancellation of the group's current child tasks and daemons.
The call returns immediately. The owner can start new children while it is active. A later `cancelChildren()` cancels those children too.

Call `$task->cancel()` to request cancellation of a task and its descendants. The call returns immediately.
A task cancelled before it starts skips its body. A cancelled owner throws `Cancelled` when it tries to start a child.
A caller outside the cancelled subtree gets `TaskCancelled` when adding a child to the group while it is finishing.
When a task is cancelled, unprotected `delay()` and `await()` calls throw `Cancelled`, even for an already completed wait.
A running task keeps control until it reaches such a call or returns. Its `finally` blocks run normally.

From another task, `await()` waits for the cancelled task and its descendants to finish, then throws
`TaskCancelled`. Its `getPrevious()` returns the `Cancelled` that cancelled the task.
Cancelling a waiter leaves the task it was waiting for under its original owner's control.
Explicit cancellation through `cancel()` or `cancelChildren()` makes an ordinary child fail with `TaskCancelled`,
even if its body catches `Cancelled` and returns. The direct parent can handle this failure by awaiting the child
as described above. A cleanup error takes precedence. Cancelling a daemon or inheriting cancellation from the
parent adds no child failure of its own.

Use `shield($body)` in cleanup to await tasks or timers after cancellation. Cancellation still reaches children.
A request during a protected wait leaves the task asleep until the wait completes. After the outermost shield
returns or throws, the next cancellation point observes the request. The callback returns or throws as usual.

Use `throwIfCancelled()` to observe cancellation without yielding. It respects `shield()`.

Use `checkpoint()` in a loop to let other ready tasks run. A fiber yields until the next batch of ready work.
The checkpoint checks cancellation before and after yielding.
Inside `shield()` it still yields.

For operations that often finish immediately, keep a `Pacer` per stream or other source of work.
Call `pace()` before each operation. With `new Pacer(perTick: 16)`, the first 16 calls in a tick proceed immediately.
Once the budget is spent, `pace()` yields once. When it resumes, it uses a slot if one is still available.
For an operation that must return immediately, use `tryPace()`. It spends one available slot or returns false
without yielding. Callers sharing a pacer share its budget.

Use `timeout($limit, $body)` to run the body in its own task. The body receives the task's group, and
`timeout()` returns the body's result once the task completes.
A positive limit starts when you call `timeout()`. The event loop observes the deadline when it processes the timer.
A zero or negative limit cancels the task before its body runs. On expiry, the task and its descendants are cancelled.
The caller waits for cleanup, including protected waits, before receiving `TimedOut`.
Its `$timeout` property holds the original limit.
Its `getPrevious()` returns the `Cancelled` that the deadline delivered to the task. A further interruption can end the cleanup wait, as in `async()`.
Errors from the body, child tasks or cleanup propagate as usual. If the caller is cancelled, it waits for cleanup before observing its cancellation.

Use `timeoutOr($limit, $body, default: $fallback)` to return a fallback after cleanup when its own deadline expires.
The default is `null`. A nested `TimedOut`, a cleanup error or caller cancellation still propagates.

Use `remaining()` to read the time left until the nearest enclosing deadline. Children inherit their
owner’s deadline. The result is zero after expiry and null without a deadline or during a shielded wait.

### Fiber-local values

Use `FiberLocal::with()` to bind a value in the calling fiber until the callback returns or throws.
Read it with `get()`. A bound null counts as set for `isset()`. Child tasks start with the default.

### Scoped values

Use `ScopedValue::with($value, $fn)` to bind a value while the callback runs. Tasks and daemons
inherit the caller’s bindings when they are created, even if the callback returns before they run.
A nested binding applies to that callback and the tasks it starts. After it returns or throws,
`get()` reads the previous binding or the default. A bound null counts as set for `isset()`.

### Timer callbacks

`timer($delay, $callback)` schedules a one-shot callback on the loop clock and returns a closure
that cancels it. Calling the closure twice or after the timer fires is harmless. The callback runs
between tasks and must not suspend. A zero or negative delay schedules it as soon as the loop processes timers.

By default the timer can wake an otherwise idle loop. Use `referenced: false` for diagnostics that
should allow deadlock detection when only diagnostic timers remain. Both modes follow virtual time.

### Unix signals

Use `awaitShutdownSignal()` to wait for SIGINT or SIGTERM, or `awaitSignal(SIGUSR1, SIGUSR2)` to choose the signals.
Both return the number received and release their subscriptions before returning.

Use `trapSignals([SIGHUP, SIGTERM], $fn)` to keep catching signals while the callback works.
The callback takes a `SignalTrap`. Call `$trap->receive()` for each delivery.
Each distinct signal stays pending once, in arrival order. Leaving the callback releases the subscriptions,
including on cancellation or failure.

Use `onSignal($signal, $handler)` with ext-pcntl to run a callback between tasks. The callback must return
without suspending. Call the returned closure to release the subscription. The last release
restores the previous signal handler. Subscribing to SIGKILL or SIGSTOP throws a `RuntimeException`.

An `onSignal()` callback can call `queue()` to queue work for the next batch.
Calling async from a handler registered directly with `pcntl_signal()` is unsupported:
PHP can invoke it while the loop is updating its own state.

### Concurrent calls

Each callable receives its task’s `Group`. Its result counts once its children finish.
Wrap built-in functions that take no arguments, for example `static fn() => getmypid()`.
For an existing task, pass `$task->await(...)`.
The combinator waits in its own worker. If you own the existing task, its failure can still cancel you.
`all()` returns their values with the original keys and order. On the first failure it cancels the other tasks and joins their cleanup before throwing.
`allSettled()` waits for every task and returns a `Settled` for each input key in order. Its `get()` returns the value or throws the task’s error.
On success, `$value` holds the returned value and `$error` is null. On failure, `$value` is null and `$error` holds the exception.
Caller cancellation interrupts the operation.

`race()` returns the first successful value after cancelling and joining the remaining tasks. If every task fails,
it throws the first failure in completion order. Use `suppressed()` on that exception to read the other failures.
Pass at least one task to `race()`.

`some($count, $tasks)` returns the first `$count` successes in completion order, preserving their keys.
It cancels and joins the remaining tasks once enough have succeeded or too many have failed.
In the latter case it throws the first failure. Passing fewer than `$count` tasks throws `ValueError`.

`each($items, $concurrency, $fn)` calls `$fn($value)` for every item using at most `$concurrency` workers.
Workers pull items as they become free, including from generators that suspend. A failure cancels the other workers.
`map()` takes the same arguments and returns the results in input order. When a key repeats, its last input wins.
Both the concurrency limit and the success count must be positive.

### Stream readiness

Create a `StreamWatcher` for a non-blocking socket or pipe. Try the read or write first, since PHP or TLS
may already have buffered data. When the operation would block, wait with `readable()` or `writable()`
and retry. Read readiness also includes EOF. Several tasks can wait on the same stream in either direction.
Cancelling a task interrupts its own wait. Closing one watcher ends only its own waits.

If the stream never buffers input in PHP, use `new StreamWatcher($stream, unbuffered: true)`.
This lets the loop skip PHP buffer checks on epoll. The option does not change the stream's buffering.
Leave it off if PHP can read ahead, or a wait may stall with unread bytes in the buffer.

Call `$watcher->close()` before `fclose($stream)`. Pending and subsequent waits return false.
You can call `close()` more than once. A wait on a closed watcher returns immediately.

Use `$watcher->delay($duration)` for a retry delay that ends early when the watcher closes.
Use `readHangUp()` to wait for peer write shutdown on epoll. Other backends wake on readability.
Use `onReadable($callback, hangUpOnly: true)` to register a one-shot callback for the same event.
Each watcher can have one pending read callback. Watchers on the same resource can register independently.
The callback runs between tasks and may register the next callback. Closing the watcher suppresses pending delivery.
Use `queue($callback)` to queue a check for the next batch, including when PHP already has buffered input.

### Awaiting a result

Return a task or deferred as `Awaitable<T>` when callers only need its result. The interface exposes
`await()`, which returns the value or throws the failure. Outside a shield, even a completed result checks caller cancellation.
The owner can keep the `Task<T>` to cancel the task or the `Deferred<T>` to supply the result.

### Deferred results

Share a `Deferred` when a producer will supply a result later. Call `complete($value)` or
`fail($error)` once. The first completion sets `$isDone`. Completing the deferred again throws `LogicException`. Every `await()` receives the same value or throws the same error.
Cancelling a waiter ends only its own wait. Outside a shield, even a completed result checks caller cancellation.
Passing `Cancelled` to `fail()` throws `ValueError`.

### Shared initialization

Create one `Once` with a callback and share it with the callers that need its result. The first
`await()` runs the callback in the calling fiber. Other callers wait and receive the same value
(including `null`) or exception. Cancelling a waiter ends only its own wait. An unshielded call to `Once::await()`
checks cancellation even when the result is already cached.

If the callback throws `Cancelled`, the caller running it receives that error. Other callers receive
`OnceCancelled` with the original cancellation as its cause. With `retryOnCancel: true`, one waiting
or later caller runs the callback again. Use this option when interrupted work is safe to repeat.

### Mutexes and semaphores

Use `synchronized($mutex, $callback)` with a `LocalMutex` for exclusive access, or a
`LocalSemaphore($permits)` to allow several callers. For a limit per key use
`synchronizedKey($semaphore, $key, $callback)` with a `LocalKeyedMutex` or `LocalKeyedSemaphore`.
Nested calls on the same fiber can enter the same critical section. Children wait their turn.

For explicit ownership, `acquire()` returns a `Lock` that any fiber can release once.
A free permit is taken immediately. Contended permits go to waiters in arrival order.
If cancellation interrupts a wait after a permit was reserved, the permit passes to the next waiter.

A custom `Lock` runs its release callback under `shield()` in the releasing fiber. To bound a cleanup wait,
use the underlying operation’s deadline, or check `now()` between bounded retries. A cancelled task can
still wait under the shield, but starting a child with `timeout()` there throws `Cancelled`.

### Channels

A `Channel($capacity)` delivers values and serves waiting senders and receivers in FIFO order.
`send()` waits for room and `receive()` waits for a value. With zero capacity they meet directly.
`trySend()` returns `SendResult::Sent`, `Full` or `Closed`. `tryReceive($default)` returns its default
when empty. Pass a distinct default if the channel carries null. `count($channel)` counts buffered values.

Call `close()` to finish. Senders then get `ChannelClosed`. Receivers drain the buffer before
`foreach` ends and `receive()` throws `ChannelClosed`. Pass an exception to `close($reason)` to
propagate it to receivers after draining. A transfer that wins a race with cancellation completes.

### Virtual time

Call `virtualTime($body)` from {main} or an async task to advance timers without sleeping.
The body runs in the caller. All tasks on the loop share the same clock, including tasks already running.
The first call starts virtual time at the current loop time. Nested and concurrent calls join it.

When the last active call returns or throws, the system clock resumes at the time reached.
Timers keep their deadlines across both switches. Queued callbacks, tasks and subscriptions stay on the loop.
Streams stay real. Ready streams get a turn before a jump, and a stream wait without a timer waits for I/O.

```php
use function Thesis\Async\{delay, now, virtualTime};
use function Thesis\Time\sec;

$elapsed = virtualTime(static function () {
    $start = now();
    delay(sec(3600));

    return now()->sub($start);
});
assert($elapsed == sec(3600));
```

Use `block($duration)` to model work that blocks the loop. On virtual time it advances the
clock immediately. Timers that became due run when control returns to the loop. Outside virtual
time it sleeps until the deadline. A negative duration throws `ValueError`.

When a wait has no ready work, timer or watched stream to wake it, the loop raises `Deadlock`.
Its message includes the caller’s wait location and the wait locations of suspended tasks in the loop.

### Randomized scheduling

By default, ready work runs in queue order. Call `randomizeSchedule($body, $seed)` to shuffle task starts,
queued callbacks and resuming fibers at the start of each batch. This works on real or virtual time.
For the same sequence of ready work, the same seed replays the order.

The schedule applies to the whole loop until the body returns or throws. Calling `randomizeSchedule()`
while another call is active throws `LogicException`.

### Observing tasks

Wrap the program in `observe($dispatcher, $fn)` to receive events from every task on the loop while
`$fn` runs. The call returns its result or propagates its exception.

```php
use Thesis\Async\Event\TaskCreated;
use Thesis\Dispatcher;
use function Thesis\Async\async;
use function Thesis\Async\observe;

$dispatcher = new Dispatcher([
    static function (TaskCreated $event) { echo "#{$event->taskId} {$event->label}\n"; },
]);
observe($dispatcher, static fn() => async($main, label: 'main'));
```

Give a task a non-empty label with `async()`, `Group::task()`, `Group::daemon()`, `timeout()` or `timeoutOr()`.
The default is null. Tasks created for entries of `all()`, `allSettled()`, `some()` and `race()`
use the array key as their label, or null for an empty key. Workers of `each()` and `map()` have no label.

Every `Event\TaskEvent` carries the task's sequential ID and the loop time, including under virtual time.

| Event | Meaning |
|---|---|
| `TaskCreated` | The task was queued. Includes its owner ID (null for a root), daemon flag, label, timeout limit and creation location. |
| `TaskStarted` | The task first runs, before its cancellation check. |
| `TaskSuspended` | The task yields its fiber. Includes the call site and, for a join, the target task ID. |
| `TaskResumed` | The task gets its fiber back. An already satisfied wait emits neither wait event. |
| `TaskCancellationRequested` | The first request to cancel this task, with its cause and source task ID when available. |
| `TaskBodyEnded` | The body and its cleanup finished. Includes their error, if any. Children may still run. |
| `TaskEnded` | All children finished. Includes the final outcome and the error on failure. |

Use `$detach = attachObserver($dispatcher)` to observe across several calls. Call `$detach()` to stop.

Overlapping observations share IDs. A listener attached mid-run can see a task whose creation it missed.
Attaching the same dispatcher twice delivers each event twice until one observation ends.
Its last observation sends `Event\ObserverDetached`. The next observation starts numbering at 1
once all dispatchers have detached. Waiting in the main program outside a task emits no wait events.
Listeners run synchronously and must not throw, suspend or change the task tree.
