<?php

declare(strict_types=1);

namespace Thesis\Async\Internal;

/** @internal Per tree. No methods on the shared store. */
final class TaskTable
{
    public array $live = [];
    public array $parents = [];
    public array $bodies = [];
    public array $deadlines = [];
    public array $tasks = [];
    public array $daemons = [];
    public array $failures = [];
    public array $flags = [];
    public array $wait = [];
    public array $joins = [];
    public array $cancel = [];
    public array $results = [];
    public array $errors = [];
    public array $pending = [];
}
