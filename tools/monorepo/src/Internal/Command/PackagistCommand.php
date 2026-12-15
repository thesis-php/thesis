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
#[AsCommand('packagist', 'Register missing packages on Packagist after the split')]
final readonly class PackagistCommand
{
    public function __construct(
        private string $root,
        private ?Api $api,
        private Packagist $packagist,
    ) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Option('List missing packages without registering them')]
        bool $dryRun = false,
    ): int {
        try {
            $monorepo = Monorepo::load($this->root);
            $listed = $this->packagist->packages(Monorepo::VENDOR);
        } catch (MonorepoException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $errors = [];

        foreach ($monorepo->packages as $package) {
            if (\in_array($package->dir, Repositories::HELD_BACK, strict: true)
                || \in_array($package->name, $listed, strict: true)
            ) {
                continue;
            }

            try {
                // The cached vendor list can lag behind a previous run.
                if ($this->packagist->exists($package->name)) {
                    continue;
                }

                if ($dryRun) {
                    $io->writeln($package->name . ' is missing from Packagist.');

                    continue;
                }

                // CI also runs this step after a partial split failure.
                $api = $this->api ?? throw new MonorepoException('Set GITHUB_TOKEN to check the split repository.');
                $repository = Repositories::ORGANIZATION . '/' . $package->dir;

                if (!Repositories::isSplit($api, $package->dir) || !Repositories::hasMain($api, $package->dir)) {
                    throw new MonorepoException($repository . ' must be a split with a main branch.');
                }

                $this->packagist->create('https://github.com/' . $repository);
                $io->writeln($package->name . ' registered on Packagist.');
            } catch (MonorepoException $exception) {
                $errors[] = $package->name . ': ' . $exception->getMessage();
            }
        }

        if ($errors !== []) {
            $io->error($errors);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
