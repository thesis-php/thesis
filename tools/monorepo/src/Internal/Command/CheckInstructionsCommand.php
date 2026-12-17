<?php

declare(strict_types=1);

namespace Thesis\Monorepo\Internal\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Thesis\Monorepo\Internal\InstructionLinks;
use function Thesis\exceptionally;

/**
 * @internal
 */
#[AsCommand('check-instructions', 'Check the size and links of agent instructions')]
final readonly class CheckInstructionsCommand
{
    private const int FILE_LIMIT = 8 * 1024;
    private const int CHAIN_LIMIT = 32 * 1024;
    private const string INSTRUCTIONS = '~(^|/)(AGENTS\.md|agents/.+|skills/(.*/)?SKILL\.md)$~Ds';
    private const array SKIP = [
        '.git', '.agents', '.claude', '.idea', '.playground', 'var', 'vendor',
        'docs/.generated', 'docs/.releases', 'docs/.vitepress/cache', 'docs/.vitepress/dist',
    ];

    public function __construct(
        private string $root,
    ) {}

    public function __invoke(SymfonyStyle $io): int
    {
        $files = iterator_to_array($this->files());
        $errors = new InstructionLinks($this->root)->check(array_keys($files));

        foreach ($files as $path => $size) {
            if ($path !== 'agents/packages.md' && str_ends_with($path, '.md') && $size > self::FILE_LIMIT) {
                $errors[] = \sprintf('%s: %d bytes (limit %d).', $path, $size, self::FILE_LIMIT);
            }

            if (basename($path) !== 'AGENTS.md') {
                continue;
            }

            $chain = $size;
            $dir = \dirname($path);

            while ($dir !== '.') {
                $dir = \dirname($dir);
                $parent = $dir === '.' ? 'AGENTS.md' : $dir . '/AGENTS.md';
                $chain += $files[$parent] ?? 0;
            }

            if ($chain > self::CHAIN_LIMIT) {
                $errors[] = \sprintf('%s: AGENTS.md chain is %d bytes (limit %d).', $path, $chain, self::CHAIN_LIMIT);
            }
        }

        if ($errors !== []) {
            sort($errors);
            $io->writeln($errors, OutputInterface::OUTPUT_RAW);
            $io->error('Fix the instruction files above. See agents/instructions.md.');

            return Command::FAILURE;
        }

        $io->success(\sprintf('Checked %d agent instruction files.', \count($files)));

        return Command::SUCCESS;
    }

    /**
     * @return \Generator<string, int> bytes by repository path
     */
    private function files(string $prefix = ''): \Generator
    {
        /** @var \SplFileInfo $file */
        foreach (new \FilesystemIterator($this->root . '/' . $prefix) as $file) {
            $name = $file->getFilename();
            $path = $prefix . $name;

            if ($file->isDir()) {
                if ($file->isLink() || $name === 'node_modules' || \in_array($path, self::SKIP, true)) {
                    continue;
                }

                yield from $this->files($path . '/');
            } elseif ($name !== '.gitignore' && preg_match(self::INSTRUCTIONS, $path) === 1) {
                yield $path => exceptionally(static fn() => filesize($file->getPathname()));
            }
        }
    }
}
