<?php

declare(strict_types=1);

namespace Thesis\Net;

use Thesis\Async\Cancelled;
use Thesis\Async\TaskCancelled;
use Time\TimeException;

/**
 * Turns a host name into IP addresses for {@see Socket::connect()}. An implementation must not block the event loop:
 * `gethostbyname()` and `dns_get_record()` do.
 *
 * @api
 */
interface HostResolver
{
    /**
     * @param non-empty-string $host
     * @return non-empty-list<non-empty-string> IP addresses in the order of preference, IPv6 without brackets
     * @throws DnsFailed if the host cannot be resolved
     * @throws TimeException if a DNS deadline exceeds the range of the loop clock
     * @throws TaskCancelled if the group cancels the lookup task
     * @throws Cancelled if cancellation of the scope interrupts host resolution
     */
    public function resolve(string $host): array;
}
