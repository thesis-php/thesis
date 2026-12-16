<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

// @phpstan-ignore class.disallowedSubtype (Only the server implements RequestBody.)
abstract readonly class CustomRequestBody implements RequestBody {}
