<?php

declare(strict_types=1);

namespace Thesis\Twig;

use Thesis\Http\BodyReader\Chunks;
use Twig\TemplateWrapper;

/**
 * Renders on demand. Reads report template failures as ReadFailed and propagate cancellation.
 * An empty string from Twig ends the current chunk, including {% flush %} with use_yield enabled.
 *
 * @api
 * @param array<string, mixed> $context
 * @param positive-int $chunkSize emit accumulated fragments once they reach this many bytes
 */
function stream(TemplateWrapper $template, array $context = [], int $chunkSize = 8192): Chunks
{
    $rendering = new Internal\Rendering($template, $context);

    return new Chunks($rendering->chunks($chunkSize));
}
