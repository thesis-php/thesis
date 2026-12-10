<?php

declare(strict_types=1);

namespace Thesis\Monorepo\Internal\Command;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;
use Thesis\Monorepo\Internal\MonorepoException;

/**
 * @internal
 */
#[AsCommand('release-docs', 'Tag a documentation revision for a stable component release')]
final readonly class ReleaseDocsCommand
{
    public function __construct(
        private string $root,
    ) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Component directory name')]
        string $package,
        #[Argument('Stable version such as v0.4.0 (defaults to the newest)')]
        ?string $release = null,
        #[Option('Documentation source commit')]
        string $commit = 'HEAD',
        #[Option('Publish the tag to origin')]
        bool $push = false,
    ): int {
        if (preg_match('/^[a-z][a-z0-9-]*$/D', $package) !== 1) {
            throw new MonorepoException('Expected a component directory name.');
        }

        $prefix = "refs/tags/{$package}/";
        $remote = $push ? trim($this->git(['remote', 'get-url', '--push', 'origin'])) : null;
        $refs = $remote === null
            ? $this->git(['for-each-ref', '--format=%(objectname) %(refname)', $prefix])
            : $this->git(['ls-remote', '--refs', '--tags', $remote, $prefix . 'v*']);

        $tags = [];
        $latest = null;

        foreach (explode("\n", trim($refs)) as $line) {
            if (preg_match('~^([0-9a-f]+)\s+refs/tags/[^/]+/(\S+)$~D', $line, $match) !== 1) {
                continue;
            }

            [, $object, $version] = $match;
            $tags[$version] = $object;

            if (preg_match('/^v\d+\.\d+\.\d+$/D', $version) === 1
                && ($latest === null || version_compare($version, $latest, '>'))) {
                $latest = $version;
            }
        }

        $release ??= $latest;

        if ($release === null || !isset($tags[$release]) || preg_match('/^v\d+\.\d+\.\d+$/D', $release) !== 1) {
            throw new MonorepoException("No matching stable release for {$package}.");
        }

        $number = 0;
        $previous = $release;
        $base = $tags[$release];

        foreach ($tags as $version => $object) {
            if (preg_match('/^' . preg_quote($release, '/') . '-docs-([1-9]\d*)$/D', $version, $match) === 1
                && (int) $match[1] > $number) {
                $number = (int) $match[1];
                $previous = $version;
                $base = $object;
            }
        }

        if ($remote !== null) {
            $this->git(['fetch', '--no-tags', '--no-write-fetch-head', $remote, $prefix . $previous]);
        }

        $source = trim($this->git(['rev-parse', '--verify', '--end-of-options', $commit . '^{commit}']));
        $dir = "packages/{$package}";
        $this->git(['cat-file', '-e', "{$source}:{$dir}/README.md"]);
        $files = ["{$dir}/README.md", "{$dir}/docs", "{$dir}/assets"];

        if ($this->git(['diff', '--name-only', $base, $source, '--', ...$files]) === '') {
            $io->writeln("Documentation matches {$package}/{$previous}.");

            return Command::SUCCESS;
        }

        $tag = "{$package}/{$release}-docs-" . ($number + 1);
        $ref = "refs/tags/{$tag}";

        if ($this->git(['tag', '--list', $tag]) === '') {
            $this->git(['tag', '--no-sign', $tag, $source]);
        } else {
            $preview = trim($this->git(['rev-parse', $ref . '^{commit}']));

            if ($this->git(['diff', '--name-only', $preview, $source, '--', ...$files]) !== '') {
                throw new MonorepoException("Local tag {$tag} contains different documentation.");
            }

            $source = $preview;
        }

        $io->writeln("Local tag {$tag} at {$source}.");

        if ($remote !== null) {
            $this->git(['push', '--no-follow-tags', $remote, "{$ref}:{$ref}"]);
            $io->writeln("Published {$tag}.");

            if ($this->git(['ls-tree', '--name-only', $source, '--', '.github/workflows/docs-tag.yaml']) === '') {
                new Process(['gh', 'workflow', 'run', 'docs.yaml', '--repo', $remote, '--ref', 'main'])->mustRun();
            }
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<string> $args
     */
    private function git(array $args): string
    {
        return new Process(['git', ...$args], cwd: $this->root, timeout: null)->mustRun()->getOutput();
    }
}
