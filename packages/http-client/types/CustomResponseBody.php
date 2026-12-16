<?php

declare(strict_types=1);

namespace Thesis\Http\Client;

// @phpstan-ignore class.disallowedSubtype (Only the client implements ResponseBody.)
abstract readonly class CustomResponseBody implements ResponseBody {}
