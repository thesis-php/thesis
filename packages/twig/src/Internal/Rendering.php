<?php

declare(strict_types=1);

namespace Thesis\Twig\Internal;

use Thesis\Async\Cancelled;
use Twig\Error\RuntimeError;
use Twig\TemplateWrapper;

/**
 * @internal
 */
final readonly class Rendering
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        private TemplateWrapper $template,
        private array $context,
    ) {}

    public function render(): string
    {
        try {
            return $this->template->render($this->context);
        } catch (RuntimeError $error) {
            self::rethrow($error);
        }
    }

    /**
     * @param positive-int $chunkSize
     * @return \Generator<int, string, mixed, void>
     */
    public function chunks(int $chunkSize): \Generator
    {
        $buffer = '';

        try {
            foreach ($this->template->stream($this->context) as $fragment) {
                $buffer .= $fragment;

                // Twig yields '' for both {% flush %} and empty interpolations.
                if ($fragment === '' || \strlen($buffer) >= $chunkSize) {
                    yield $buffer;
                    $buffer = '';
                }
            }
        } catch (RuntimeError $error) {
            self::rethrow($error);
        }

        // Chunks skips empty strings, including the tail after a final flush.
        yield $buffer;
    }

    private static function rethrow(RuntimeError $error): never
    {
        // Twig wraps errors thrown by template functions, including task cancellation.
        $cause = $error->getPrevious();

        throw $cause instanceof Cancelled ? $cause : $error;
    }
}
