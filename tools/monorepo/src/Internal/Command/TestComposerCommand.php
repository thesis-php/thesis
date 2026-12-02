<?php

declare(strict_types=1);

namespace Thesis\Monorepo\Internal\Command;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Thesis\Monorepo\Internal\Generator;
use Thesis\Monorepo\Internal\Json;
use Thesis\Monorepo\Internal\Monorepo;

/**
 * @internal
 */
#[AsCommand('test-composer', 'Print the Composer manifest for testing a package alone')]
final readonly class TestComposerCommand
{
    public function __construct(
        private string $root,
    ) {}

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Package directory name')]
        string $package,
    ): int {
        $composer = Generator::testComposer(Monorepo::load($this->root), $package);
        $io->write(Json::encode($composer), type: OutputInterface::OUTPUT_RAW);

        return Command::SUCCESS;
    }
}
