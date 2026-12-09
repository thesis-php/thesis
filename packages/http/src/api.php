<?php

declare(strict_types=1);

namespace Thesis\Http;

use Thesis\Http\Body\StringBody;

/**
 * @api
 */
const EMPTY_HEADERS = new Headers();

/**
 * @api
 */
const EMPTY_BODY = new StringBody('');
