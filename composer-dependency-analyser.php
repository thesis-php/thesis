<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;
use Thesis\Monorepo\Internal\Monorepo;
use Thesis\Monorepo\Internal\Tools;

return Tools
    ::of(Monorepo::load(__DIR__))
    ->ignoreOptionalDependencies(new Configuration())
    // PHPStan supplies its own PHP-Parser nodes to extensions. The analyser finds the classes
    // in the development dependency used by the Kafka generator.
    ->ignoreErrorsOnPackageAndPaths(
        packageName: 'nikic/php-parser',
        paths: [
            __DIR__ . '/packages/phpstan/src',
        ],
        errorTypes: [ErrorType::DEV_DEPENDENCY_IN_PROD],
    )
    // thesis/time takes \RoundingMode from it below PHP 8.4, where the analyser runs the class is native.
    ->ignoreErrorsOnPackage('symfony/polyfill-php84', [ErrorType::UNUSED_DEPENDENCY])
;
