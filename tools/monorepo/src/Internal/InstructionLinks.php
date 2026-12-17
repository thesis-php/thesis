<?php

declare(strict_types=1);

namespace Thesis\Monorepo\Internal;

use Dom\HTMLDocument;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use function Thesis\exceptionally;

/**
 * @internal
 */
final class InstructionLinks
{
    private readonly GithubFlavoredMarkdownConverter $markdown;

    /**
     * @var array<string, HTMLDocument>
     */
    private array $documents = [];

    /**
     * @var array<string, array<string, true>>
     */
    private array $anchors = [];

    public function __construct(
        private readonly string $root,
    ) {
        $this->markdown = new GithubFlavoredMarkdownConverter();
    }

    /**
     * @param list<string> $paths repository paths of instruction files
     * @return list<string> broken links and missing entries in AGENTS.md
     */
    public function check(array $paths): array
    {
        $errors = [];
        $links = [];

        foreach ($paths as $source) {
            if (!str_ends_with($source, '.md')) {
                continue;
            }

            foreach ($this->document($source)->querySelectorAll('a[href], img[src]') as $element) {
                $link = $element->getAttribute('href') ?? $element->getAttribute('src');
                \assert($link !== null);

                if (preg_match('~^([a-z][a-z0-9+.-]*:|//)~i', $link) === 1) {
                    continue;
                }

                $parts = explode('#', $link, 2);
                $target = $this->resolve($source, $parts[0]);
                $fragment = rawurldecode($parts[1] ?? '');

                if ($target === null || !$this->hasAnchor($target, $fragment)) {
                    $errors[] = \sprintf('%s: broken link %s', $source, $link);
                }

                if ($target !== null && $element->localName === 'a') {
                    $links[$source][$target] = true;
                }
            }
        }

        foreach ($paths as $path) {
            if (preg_match('~^((?:.*/)?)(agents/.+)$~Ds', $path, $match) !== 1) {
                continue;
            }

            $owner = $match[1] . 'AGENTS.md';

            if (!isset($links[$owner][$path])) {
                $errors[] = \sprintf('%s: add a direct link to %s', $owner, $match[2]);
            }
        }

        return $errors;
    }

    private function resolve(string $source, string $url): ?string
    {
        $path = rawurldecode(explode('?', $url, 2)[0]);

        if ($path === '') {
            return $source;
        }

        if (str_contains($path, "\0")) {
            return null;
        }

        if (!str_starts_with($path, '/')) {
            $path = \dirname($source) . '/' . $path;
        }

        // Keep the name used in the link. A symlink under agents/ needs its own entry in AGENTS.md.
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                if (array_pop($segments) === null) {
                    return null;
                }
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        $target = implode('/', $segments);
        $real = realpath($this->root . '/' . $target);

        if ($real === false || !str_starts_with($real . '/', $this->root . '/')) {
            return null;
        }

        $isDirectoryLink = str_ends_with($path, '/') || str_ends_with($path, '/.') || str_ends_with($path, '/..');

        return $isDirectoryLink && !is_dir($real) ? null : $target;
    }

    private function hasAnchor(string $target, string $fragment): bool
    {
        if ($fragment === '' || !str_ends_with($target, '.md') || is_dir($this->root . '/' . $target)) {
            return true;
        }

        $this->anchors[$target] ??= $this->collectAnchors($target);

        return isset($this->anchors[$target][$fragment]);
    }

    /**
     * @return array<string, true>
     */
    private function collectAnchors(string $target): array
    {
        $document = $this->document($target);
        $anchors = [];

        foreach ($document->querySelectorAll('h1, h2, h3, h4, h5, h6') as $heading) {
            $text = mb_strtolower(trim($heading->textContent ?? ''));
            $slug = preg_replace('/[^\p{L}\p{M}\p{N}_ -]/u', '', $text);
            \assert($slug !== null);
            $base = str_replace(' ', '-', $slug);
            $id = $base;

            // GitHub appends -1, -2, ... to repeated headings.
            for ($i = 1; isset($anchors[$id]); ++$i) {
                $id = $base . '-' . $i;
            }

            $anchors[$id] = true;
        }

        foreach ($document->querySelectorAll('[id]') as $element) {
            $anchors[$element->id] = true;
        }

        foreach ($document->querySelectorAll('a[name]') as $element) {
            $name = $element->getAttribute('name');
            \assert($name !== null);
            $anchors[$name] = true;
        }

        return $anchors;
    }

    private function document(string $path): HTMLDocument
    {
        if (!isset($this->documents[$path])) {
            $source = exceptionally(fn() => file_get_contents($this->root . '/' . $path));

            if (basename($path) === 'SKILL.md') {
                $source = preg_replace('/\A---\h*\R.*?^---\h*(?:\R|\z)/ms', '', $source);
                \assert($source !== null);
            }

            $html = $this->markdown->convert($source)->getContent();
            $this->documents[$path] = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        }

        return $this->documents[$path];
    }
}
