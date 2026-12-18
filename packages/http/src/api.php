<?php

declare(strict_types=1);

namespace Thesis\Http;

/**
 * @api
 */
const EMPTY_HEADERS = new Headers();

/**
 * @api
 */
const EMPTY_BODY = new BodyReader\Bytes('');

/**
 * Default maximum number of payload bytes to collect in memory.
 *
 * @api
 */
const DEFAULT_BUFFER_LIMIT = 8 * 1024 * 1024;
