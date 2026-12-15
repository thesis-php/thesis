<?php

declare(strict_types=1);

namespace Thesis\Monorepo\Tests\Packagist;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Testo\Assert;
use Testo\Test;
use Thesis\Monorepo\Internal\Command\PackagistCommand;
use Thesis\Monorepo\Tests\Fixture;
use Thesis\Monorepo\Tests\GitHub\FakeApi;

#[Test]
final readonly class PackagistCommandTest
{
    private const array SPLIT = [
        'repos/thesis-php/io' => ['full_name' => 'thesis-php/io'],
        'repos/thesis-php/io/rulesets' => [['id' => 1, 'name' => 'read-only branches']],
        'repos/thesis-php/io/branches/main' => ['name' => 'main'],
    ];

    public static function registersNewSplitAndSkipsExistingAndHeldBackPackages(): void
    {
        $fixture = new Fixture()->package('io')->package('net')->package('amqp');
        $packagist = new FakePackagist(['thesis/net']);

        [$code, $output] = self::run($fixture, new FakeApi(self::SPLIT), $packagist);

        Assert::same($code, Command::SUCCESS);
        Assert::same($packagist->lookups, ['thesis/io']);
        Assert::same($packagist->created, ['https://github.com/thesis-php/io']);
        Assert::string($output)->contains('thesis/io registered on Packagist');
    }

    public static function rechecksNamesMissingFromTheCachedList(): void
    {
        $packagist = new FakePackagist(['thesis/io'], unlisted: ['thesis/io']);

        [$code] = self::run(new Fixture()->package('io'), new FakeApi(self::SPLIT), $packagist);

        Assert::same($code, Command::SUCCESS);
        Assert::same($packagist->lookups, ['thesis/io']);
        Assert::same($packagist->created, []);
    }

    public static function reportsMissingPackageWithoutRegisteringInDryRun(): void
    {
        $fixture = new Fixture()->package('io');
        $packagist = new FakePackagist();

        [$code, $output] = self::run($fixture, new FakeApi(self::SPLIT), $packagist, dryRun: true);

        Assert::same($code, Command::SUCCESS);
        Assert::same($packagist->created, []);
        Assert::string($output)->contains('thesis/io');
    }

    public static function refusesAnOlderRepositoryAndRegistersTheOtherPackage(): void
    {
        $fixture = new Fixture()->package('cache')->package('io');
        $api = new FakeApi([
            ...self::SPLIT,
            'repos/thesis-php/cache' => ['full_name' => 'thesis-php/cache'],
            'repos/thesis-php/cache/branches/main' => ['name' => 'main'],
        ]);
        $packagist = new FakePackagist();

        [$code, $output] = self::run($fixture, $api, $packagist);

        Assert::same($code, Command::FAILURE);
        Assert::string($output)->contains('thesis/cache');
        Assert::same($packagist->created, ['https://github.com/thesis-php/io']);
    }

    public static function refusesASplitWithoutMain(): void
    {
        $resources = self::SPLIT;
        unset($resources['repos/thesis-php/io/branches/main']);
        $packagist = new FakePackagist();

        [$code, $output] = self::run(new Fixture()->package('io'), new FakeApi($resources), $packagist);

        Assert::same($code, Command::FAILURE);
        Assert::string($output)->contains('main');
        Assert::same($packagist->created, []);
    }

    public static function reportsPackagistFailureWithThePackageName(): void
    {
        $fixture = new Fixture()->package('io');
        $packagist = new FakePackagist(failing: 'Packagist is down.');

        [$code, $output] = self::run($fixture, new FakeApi(self::SPLIT), $packagist);

        Assert::same($code, Command::FAILURE);
        Assert::string($output)->contains('thesis/io: Packagist is down.');
    }

    /**
     * @return array{int, string}
     */
    private static function run(Fixture $fixture, FakeApi $api, FakePackagist $packagist, bool $dryRun = false): array
    {
        $application = new Application();
        $application->addCommand(new PackagistCommand($fixture->root, $api, $packagist));
        $tester = new CommandTester($application->find('packagist'));
        $code = $tester->execute(['--dry-run' => $dryRun], ['decorated' => false]);

        return [$code, $tester->getDisplay()];
    }
}
