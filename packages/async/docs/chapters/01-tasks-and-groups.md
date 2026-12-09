# Tasks and groups

| Call | Returns | When it returns |
| --- | --- | --- |
| `async($body)` | The body's result | After the task and its children finish |
| `$group->task($body)` | A `Task` for an ordinary child | Once the child is scheduled |
| `$group->daemon($body)` | A `Task` for a background child | Once the child is scheduled |
| `$task->await()` | The task's result | When the task completes successfully |

All three calls that start tasks accept a callable body and an optional non-empty string `$label`.
The body receives its own `Group` and can return a value of any type.

## Completion

A task completes when its body and all its children have finished. It waits for ordinary children even if its body
never calls `await()`. Once its body and ordinary children finish, it cancels any remaining daemons and waits for
their cleanup. The group rejects new children during this shutdown.

Read `$task->isDone` to check for completion without waiting. It is also true after failure or cancellation.
Several callers can await the same task.

## Cancellation

`$task->cancel()` requests cancellation of the task and its descendants.
`$group->cancelChildren()` requests cancellation of its current children, including daemons.
The group owner can continue and start more children.

## Failures

If the body throws, `async()` or `await()` throws its exception. An unhandled child failure also fails the parent.
The direct parent can catch a child's exception if it is already awaiting that child when the failure occurs.
Otherwise the failure requests cancellation of the parent and its other children. Awaiting the child later
still delivers the exception and leaves that cancellation in effect.

Awaiting a cancelled task throws `TaskCancelled`. If the caller itself is cancelled, its wait can throw `Cancelled`.

For a walkthrough with examples, see [Getting started with async](/guides/getting-started-with-async/).
