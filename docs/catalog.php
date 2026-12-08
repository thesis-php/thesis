<?php

declare(strict_types=1);

use Thesis\Monorepo\Internal\Monorepo;

require dirname(__DIR__) . '/vendor/autoload.php';

$monorepo = Monorepo::load(dirname(__DIR__));
$catalog = [];

foreach ($monorepo->packages as $package) {
    if ($package->manifest->documentation === null) {
        continue;
    }

    $catalog[] = [
        'dir' => $package->dir,
        'icon' => $package->manifest->documentation->icon,
        'description' => $package->manifest->description,
    ];
}

echo json_encode($catalog, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
