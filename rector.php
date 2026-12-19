<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Attribute\SortAttributeNamedArgsRector;
use Rector\CodeQuality\Rector\FuncCall\SortCallLikeNamedArgsRector;
use Rector\Config\RectorConfig;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php80\Rector\Class_\StringableForToStringRector;
use Rector\Php85\Rector\FuncCall\OrdSingleByteRector;
use Rector\Php85\Rector\Property\AddOverrideAttributeToOverriddenPropertiesRector;
use Thesis\Monorepo\Internal\Monorepo;
use Thesis\Monorepo\Internal\Tools;
use Thesis\Rector\ApiPromotionRector;
use Thesis\Rector\RemoveRedundantStringableRector;

return RectorConfig
    ::configure()
    ->withPaths([
        __DIR__ . '/bin/monorepo',
        __DIR__ . '/packages/hot-reload/bin/hot-reload',
        __DIR__ . '/tools',
        __DIR__ . '/packages',
    ])
    ->withRootFiles()
    ->withParallel()
    // The container cache goes to var/cache: in /tmp of the Docker container (the default) it is rebuilt on every run
    // and cannot be written once the disk of the Docker VM is full. Not a directory of its own: Rector requires
    // the directory to exist, and `make` creates only var.
    ->withCache(cacheDirectory: __DIR__ . '/var/rector', containerCacheDirectory: __DIR__ . '/var')
    // Not up to the PHP of composer.json: the syntax of PHP 8.6 waits until every analyzer parses it (agents/php.md).
    ->withPhpSets(php85: true)
    ->withRules([
        ApiPromotionRector::class,
        RemoveRedundantStringableRector::class,
        SortCallLikeNamedArgsRector::class,
        SortAttributeNamedArgsRector::class,
    ])
    ->withSkip([
        // ApiPromotionRector delegates to this rule outside internal constructors of API classes.
        ClassPropertyAssignToConstructorPromotionRector::class,
        StringableForToStringRector::class,
        AddOverrideAttributeToOverriddenPropertiesRector::class,
        // Adding [0] can hide invalid input to ord() and repeats the lookup in ord($bytes[$offset] ?? throw ...).
        OrdSingleByteRector::class,
        // The fixtures call functions with named arguments out of order on purpose.
        SortCallLikeNamedArgsRector::class => [__DIR__ . '/packages/phpstan/types'],
        ...Tools::of(Monorepo::load(__DIR__))->rectorSkips,
    ])
;
