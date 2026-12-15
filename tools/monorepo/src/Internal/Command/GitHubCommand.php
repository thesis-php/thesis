<?php

declare(strict_types=1);

namespace Thesis\Monorepo\Internal\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Thesis\Monorepo\Internal\GitHub\Api;
use Thesis\Monorepo\Internal\GitHub\Repositories;
use Thesis\Monorepo\Internal\Monorepo;
use Thesis\Monorepo\Internal\MonorepoException;
use Thesis\Monorepo\Internal\Packagist\Packagist;

/**
 * @internal
 */
#[AsCommand('github', 'Bring the repository of every package to the state of its manifest')]
final readonly class GitHubCommand
{
    public function __construct(
        private string $root,
        private ?Api $api,
        private Packagist $packagist,
    ) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Print the changes without making them')]
        bool $dryRun = false,
    ): int {
        if ($this->api === null) {
            $io->error('Set GITHUB_TOKEN, e.g. GITHUB_TOKEN=$(gh auth token) make github ARGS=--dry-run.');

            return Command::FAILURE;
        }

        try {
            $monorepo = Monorepo::load($this->root);
            $synced = Repositories::sync($monorepo, $this->api, $this->packagist, $dryRun);
        } catch (MonorepoException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->listing($synced->changes);

        if ($synced->errors !== []) {
            $io->error($synced->errors);

            return Command::FAILURE;
        }

        if ($dryRun && $synced->changes !== []) {
            $io->warning(\sprintf('Dry run: %d change(s) not made.', \count($synced->changes)));
        } else {
            $io->success(\sprintf('%d repositories are in sync.', \count($monorepo->packages)));
        }

        return Command::SUCCESS;
    }
}
