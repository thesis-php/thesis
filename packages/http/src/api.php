<?php

declare(strict_types=1);

namespace Thesis\Http;

use Thesis\Http\Body\InMemory;

/**
 * @api
 */
const EMPTY_HEADERS = new Headers();

/**
 * @api
 */
const EMPTY_BODY = new InMemory('');

/**
 * Default maximum number of payload bytes to collect in memory.
 *
 * @api
 */
const DEFAULT_BUFFER_LIMIT = 8 * 1024 * 1024;
