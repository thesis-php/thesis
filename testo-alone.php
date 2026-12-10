<?php

declare(strict_types=1);

use Testo\Application\Config\ApplicationConfig;
use Testo\Application\Config\SuiteConfig;
use Thesis\TestoPlugin\Internal\PhpErrorsPlugin;

// The tests of a package installed alone by `make test-alone`, run in its copy with a vendor/ of its own.
// Packages tested on older PHP run without thesis/testo-plugin.
$package = getcwd();
assert($package !== false);
$name = basename($package);
assert($name !== '');

return new ApplicationConfig(
    src: [$package . '/src'],
    suites: [new SuiteConfig(name: $name, location: [$package . '/tests'])],
    plugins: class_exists(PhpErrorsPlugin::class) ? [new PhpErrorsPlugin()] : [],
);
