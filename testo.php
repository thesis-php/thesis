<?php

declare(strict_types=1);

use Testo\Application\Config\ApplicationConfig;
use Thesis\Monorepo\Internal\Monorepo;
use Thesis\Monorepo\Internal\Tools;
use Thesis\TestoPlugin\Internal\PhpErrorsPlugin;

$tools = Tools::of(Monorepo::load(__DIR__));

return new ApplicationConfig(
    src: $tools->testoSrc,
    suites: $tools->testoSuites,
    plugins: [new PhpErrorsPlugin()],
);
