<?php

declare(strict_types=1);

namespace Thesis\Async;

/**
 * A semaphore with one permit.
 *
 * @api
 */
interface Mutex extends Semaphore {}
