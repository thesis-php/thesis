<?php

declare(strict_types=1);

namespace Thesis\Monorepo\Tests\Release;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Testo\Assert;
use Testo\Test;
use Thesis\Monorepo\Internal\Command\ReleaseDocsCommand;
use Thesis\Monorepo\Tests\Split\Repository;

#[Test]
final readonly class ReleaseDocsCommandTest
{
    public static function publishesThePreviewAfterAnUnrelatedCommit(): void
    {
        $remote = new Repository();
        $readme = 'packages/sample/README.md';
        $remote->commit('Release sample', [$readme => 'Released', '.github/workflows/docs-tag.yaml' => 'trigger']);
        $remote->git->run(['tag', 'sample/v0.1.0']);
        $local = new Repository(cloneOf: $remote);
        $preview = $local->commit('Correct the guide', [$readme => 'Corrected']);
        $tester = self::command($local);
        Assert::same($tester->execute(['package' => 'sample']), Command::SUCCESS);
        $local->commit('Change another package');

        Assert::same($tester->execute(['package' => 'sample', '--push' => true]), Command::SUCCESS);
        Assert::same($remote->id('refs/tags/sample/v0.1.0-docs-1'), $preview);
    }

    public static function numbersRevisionsIndependentlyOfGitSortPreferences(): void
    {
        $repository = new Repository();
        $readme = 'packages/sample/README.md';
        $repository->commit('Release sample', [$readme => 'Released']);
        $repository->git->run(['tag', 'sample/v0.1.0']);
        $repository->git->run(['tag', 'sample/v0.1.0-docs-2']);
        $repository->git->run(['tag', 'sample/v0.1.0-docs-10']);
        $repository->git->run(['config', 'versionsort.suffix', '-docs-10']);
        $commit = $repository->commit('Correct the guide', [$readme => 'Corrected']);

        Assert::same(self::command($repository)->execute(['package' => 'sample']), Command::SUCCESS);
        Assert::same($repository->id('refs/tags/sample/v0.1.0-docs-11'), $commit);
    }

    private static function command(Repository $repository): CommandTester
    {
        $application = new Application();
        $application->addCommand(new ReleaseDocsCommand($repository->dir));

        return new CommandTester($application->find('release-docs'));
    }
}
