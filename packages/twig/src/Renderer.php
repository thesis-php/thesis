<?php

declare(strict_types=1);

namespace Thesis\Twig;

use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use Thesis\Async\Cancelled;
use Thesis\Http\BodyReader;
use Thesis\Http\Server\Response;
use Thesis\Http\Status;
use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use Twig\TemplateWrapper;

/**
 * Sets the response media type from the template name, defaulting to HTML.
 *
 * @api
 * @phpstan-import-type StatusCode from Status
 */
final readonly class Renderer
{
    private ExtensionMimeTypeDetector $types;

    public function __construct(
        private Environment $twig,
    ) {
        $this->types = new ExtensionMimeTypeDetector();
    }

    /**
     * Renders the whole template before returning the response.
     *
     * @param array<string, mixed> $context
     * @param StatusCode $status
     * @throws LoaderError if Twig cannot find a template
     * @throws SyntaxError if Twig cannot compile a template
     * @throws RuntimeError if Twig fails to load or render a template
     * @throws \ValueError if the Twig charset contains an invalid header character
     * @throws Cancelled if loading or rendering observes cancellation
     */
    public function render(string|TemplateWrapper $template, array $context = [], int $status = Status::OK): Response
    {
        $template = $this->twig->load($template);
        $rendering = new Internal\Rendering($template, $context);

        return $this->respond($template, $rendering->render(), $status);
    }

    /**
     * Loads the template now. Rendering starts on the first read.
     * Reads propagate cancellation and report template failures as ReadFailed.
     *
     * @param array<string, mixed> $context
     * @param StatusCode $status
     * @param positive-int $chunkSize emit accumulated fragments once they reach this many bytes
     * @throws LoaderError if Twig cannot find the template
     * @throws SyntaxError if Twig cannot compile the template
     * @throws RuntimeError if Twig fails to load the template
     * @throws \ValueError if the Twig charset contains an invalid header character
     * @throws Cancelled if loading observes cancellation
     */
    public function stream(
        string|TemplateWrapper $template,
        array $context = [],
        int $status = Status::OK,
        int $chunkSize = 8192,
    ): Response {
        $template = $this->twig->load($template);

        return $this->respond($template, stream($template, $context, $chunkSize), $status);
    }

    /**
     * @param StatusCode $status
     */
    private function respond(TemplateWrapper $template, string|BodyReader $body, int $status): Response
    {
        $name = basename($template->getTemplateName(), '.twig');
        $type = $this->types->detectMimeTypeFromPath($name) ?? 'text/html';

        if ($type === 'text/html' && $this->twig->getCharset() === 'UTF-8') {
            // The general path builds the same headers. The HTML factory shares them across responses.
            // @infection-ignore ReturnRemoval
            return Response::html($body, $status);
        }

        if (str_starts_with($type, 'text/')) {
            $type .= '; charset=' . strtolower($this->twig->getCharset());
        }

        return new Response(status: $status, headers: ['Content-Type' => $type], body: $body);
    }
}
