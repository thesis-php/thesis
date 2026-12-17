<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;
use Thesis\Monorepo\Internal\Monorepo;
use Thesis\Monorepo\Internal\Tools;

return Tools
    ::of(Monorepo::load(__DIR__))
    ->ignoreOptionalDependencies(new Configuration())
    // PHPStan and Rector supply their own PHP-Parser nodes to rules. The analyser finds the classes
    // in the copy installed by infection/infection and reports a shadow dependency.
    ->ignoreErrorsOnPackageAndPaths(
        packageName: 'nikic/php-parser',
        paths: [
            __DIR__ . '/packages/phpstan-extension/src',
            __DIR__ . '/tools/phpstan/src',
            __DIR__ . '/tools/rector/src',
        ],
        errorTypes: [ErrorType::SHADOW_DEPENDENCY],
    )
    // thesis/time takes \RoundingMode from it below PHP 8.4, where the analyser runs the class is native.
    ->ignoreErrorsOnPackage('symfony/polyfill-php84', [ErrorType::UNUSED_DEPENDENCY])
;
