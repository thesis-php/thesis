<?php

declare(strict_types=1);

namespace Thesis\Monorepo\Tests;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Testo\Assert;
use Testo\Test;
use Thesis\Monorepo\Internal\Command\CheckInstructionsCommand;
use function Thesis\exceptionally;

#[Test]
final readonly class CheckInstructionsCommandTest
{
    public static function acceptsBothLimitsAndCountsOnlyAncestors(): void
    {
        $full = str_repeat('a', 8 * 1024);
        $fixture = new Fixture()
            ->file('AGENTS.md', $full)
            ->file('packages/AGENTS.md', $full)
            ->file('packages/a/AGENTS.md', str_pad("[Topic](agents/topic.md)\n", 8 * 1024, 'a'))
            ->file('packages/b/AGENTS.md', $full)
            ->file('packages/a/agents/topic.md', $full)
            ->file('packages/a/src/AGENTS.md', $full)
        ;

        [$code] = self::run($fixture);

        Assert::same($code, Command::SUCCESS);
    }

    public static function reportsEveryOversizedFileInBytes(): void
    {
        $large = str_repeat('é', 4096) . "\n";
        $fixture = new Fixture()
            ->file('AGENTS.md', $large)
            ->file('.github/AGENTS.md', $large)
            ->file('docs/AGENTS.md', $large)
            ->file('agents/tests.md', $large)
            ->file('packages/a/agents/topic.md', $large)
            ->file('tools/monorepo/agents/split.md', $large)
            ->file('skills/SKILL.md', $large)
            ->file('skills/review/SKILL.md', $large)
            ->file('packages/a/skills/guide/SKILL.md', $large)
        ;

        [$code, $output] = self::run($fixture);

        Assert::same($code, Command::FAILURE);
        Assert
            ::string("\n" . $output)
            ->contains("\nAGENTS.md: 8193 bytes (limit 8192).")
            ->contains('.github/AGENTS.md: 8193 bytes')
            ->contains('docs/AGENTS.md: 8193 bytes')
            ->contains('agents/tests.md: 8193 bytes')
            ->contains('packages/a/agents/topic.md: 8193 bytes')
            ->contains('tools/monorepo/agents/split.md: 8193 bytes')
            ->contains('skills/SKILL.md: 8193 bytes')
            ->contains('skills/review/SKILL.md: 8193 bytes')
            ->contains('packages/a/skills/guide/SKILL.md: 8193 bytes')
        ;
    }

    public static function countsAncestorsAcrossDirectoriesWithoutInstructions(): void
    {
        $full = str_repeat('a', 8 * 1024);
        $fixture = new Fixture()
            ->file('AGENTS.md', $full)
            ->file('tools/AGENTS.md', $full)
            ->file('tools/a/AGENTS.md', $full)
            ->file('tools/a/src/AGENTS.md', $full)
            ->file('tools/a/src/Internal/Git/AGENTS.md', 'x')
        ;

        [$code, $output] = self::run($fixture);

        Assert::same($code, Command::FAILURE);
        Assert::string($output)->contains('tools/a/src/Internal/Git/AGENTS.md')->contains('32769')->contains('32768');
    }

    public static function exemptsTheCatalogFromSizeLimitsAndSkipsInstalledCopiesAndOrdinaryDocumentation(): void
    {
        $large = str_repeat('a', 8 * 1024 + 1);
        $fixture = new Fixture()
            ->file('AGENTS.md', '[Catalog](agents/packages.md)')
            ->file('agents/packages.md', $large)
            ->file('packages/a/performance.md', $large)
            ->file('packages/a/README.md', $large)
            ->file('.agents/skills/review/SKILL.md', $large)
            ->file('vendor/library/AGENTS.md', $large)
            ->file('var/alone/a/AGENTS.md', $large)
            ->file('docs/node_modules/library/AGENTS.md', $large)
        ;

        [$code] = self::run($fixture);

        Assert::same($code, Command::SUCCESS);
    }

    public static function followsLocalLinksFromEachDocument(): void
    {
        $fixture = new Fixture()
            ->file('AGENTS.md', <<<'MD'
                See [`PHP`][php], [the package](/packages/a/AGENTS.md), [skills](skills/) and [the guide](#guide).

                [php]: ./agents/php.md#public-api

                ## Guide

                See [skills](skills/.) and [the root](skills/..).
                Ignore [this](https://example.org), [that](//example.org) and [mail](mailto:help@example.org).
                `[inline](missing.md)`
                <!-- [comment](missing.md) -->

                ```md
                [example](missing.md)
                ```
                MD)
            ->file('agents/php.md', "## Public `@api`\n\n[More](#public-api-1)\n\n## Public `@api`\n")
            ->file('packages/a/AGENTS.md', '[Guide](agents/api/a%20guide.md "Read this") [Data](agents/data.txt)')
            ->file('packages/a/agents/api/a guide.md', '[Usage](../../README.md?plain=1#example)')
            ->file('packages/a/agents/data.txt', 'data')
            ->file('packages/a/README.md', '<a id="example"></a>')
            ->file('skills/review/SKILL.md', '[Read](../../agents/php.md)')
        ;

        [$code] = self::run($fixture);

        Assert::same($code, Command::SUCCESS);
    }

    public static function requiresDirectLinksFromTheOwnerOfEveryFileUnderAgents(): void
    {
        $fixture = new Fixture()
            ->file('AGENTS.md', '[Topic](packages/a/agents/topic.md) [Guide](agents/guide.md)')
            ->file('agents/guide.md', '[Catalog](packages.md)')
            ->file('agents/packages.md', 'Generated')
            ->file('packages/a/AGENTS.md', <<<'MD'
                `[Topic](agents/topic.md)`
                ![Image](agents/data.txt)

                ```
                [Example](agents/topic.md)
                ```
                MD)
            ->file('packages/a/agents/topic.md', 'Topic')
            ->file('packages/a/agents/data.txt', 'Data')
            ->file('tools/a/agents/git/split.md', 'Missing AGENTS.md')
        ;

        [$code, $output] = self::run($fixture);

        Assert::same($code, Command::FAILURE);
        Assert
            ::string($output)
            ->contains('AGENTS.md: add a direct link to agents/packages.md')
            ->contains('packages/a/AGENTS.md: add a direct link to agents/topic.md')
            ->contains('packages/a/AGENTS.md: add a direct link to agents/data.txt')
            ->contains('tools/a/AGENTS.md: add a direct link to agents/git/split.md')
        ;
    }

    public static function recognizesDirectLinksToSymlinks(): void
    {
        $fixture = new Fixture()
            ->file('AGENTS.md', '[Guide](agents/guide.md#fixture) [Topic](agents/./topic.md)')
            ->file('agents/topic.md', '[Guide](guide.md)')
        ;
        exceptionally(static fn() => symlink('../README.md', $fixture->root . '/agents/guide.md'));

        [$code] = self::run($fixture);

        Assert::same($code, Command::SUCCESS);
    }

    public static function ignoresMarkdownInSkillMetadata(): void
    {
        $fixture = new Fixture()->file('skills/review/SKILL.md', <<<'MD'
            ---
            name: review
            description: "Checks [examples](missing.md)"
            ---

            [Review](../../README.md#fixture)
            MD);

        [$code] = self::run($fixture);

        Assert::same($code, Command::SUCCESS);
    }

    public static function reportsBrokenPathsAndFragmentsTogether(): void
    {
        $fixture = new Fixture()
            ->file('AGENTS.md', '[Catalog](agents/packages.md) [Local](#missing) [Package](packages/a/AGENTS.md)')
            ->file('agents/packages.md', <<<'MD'
                [Deleted](gone.md) ![Logo](logo.png) [Outside](../../)
                [Dir](../README.md/) [Dot](../README.md/.) [Parent](../README.md/child/..)
                MD)
            ->file('packages/a/AGENTS.md', '[Scope](agents/scope.md#old-title)')
            ->file('packages/a/agents/scope.md', <<<'MD'
                # New title

                [README](../README.md#gone)

                ```
                ## Old title
                ```
                MD)
            ->file('packages/a/README.md', '# Usage')
            ->file('skills/review/SKILL.md', "---\nname: review\n---\n\n[Source](../../missing.php)")
        ;

        [$code, $output] = self::run($fixture);

        Assert::same($code, Command::FAILURE);
        Assert
            ::string($output)
            ->contains('AGENTS.md: broken link #missing')
            ->contains('agents/packages.md: broken link gone.md')
            ->contains('agents/packages.md: broken link logo.png')
            ->contains('agents/packages.md: broken link ../../')
            ->contains("agents/packages.md: broken link ../README.md/\n")
            ->contains('agents/packages.md: broken link ../README.md/.')
            ->contains('agents/packages.md: broken link ../README.md/child/..')
            ->contains('packages/a/AGENTS.md: broken link agents/scope.md#old-title')
            ->contains('packages/a/agents/scope.md: broken link ../README.md#gone')
            ->contains('skills/review/SKILL.md: broken link ../../missing.php')
        ;
    }

    /**
     * @return array{int, string}
     */
    private static function run(Fixture $fixture): array
    {
        $application = new Application();
        $application->addCommand(new CheckInstructionsCommand($fixture->root));
        $tester = new CommandTester($application->find('check-instructions'));
        $code = $tester->execute([], ['decorated' => false]);

        return [$code, $tester->getDisplay()];
    }
}
