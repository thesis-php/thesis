<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * A service whose background tasks belong to an explicit group.
 *
 * @api
 */
interface Service
{
    /**
     * Starts background work in the service group. Release partial resources if startup fails.
     * On successful return, callers can use the service immediately.
     *
     * @throws \LogicException if startup is in progress, the service has started or the group has shut down
     * @throws TaskCancelled if the service group or a task needed for startup was cancelled
     * @throws Cancelled if the calling task was cancelled
     * @throws \Throwable if the service fails during startup, for example while binding a listener
     */
    public function start(Group $group): void;

    /**
     * Requests shutdown and waits for all background work owned by the service to finish.
     * Call from outside that work while its group can still run. May be called repeatedly.
     *
     * @throws \Throwable if shutdown or a background task fails
     * @throws TaskCancelled if the background task being joined was cancelled
     * @throws Cancelled if the calling task was cancelled while waiting
     */
    public function stop(): void;
}
