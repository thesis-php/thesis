<?php

declare(strict_types=1);

namespace Thesis\AsyncX;

/**
 * One permit per key.
 *
 * @api
 */
interface KeyedMutex extends KeyedSemaphore {}
