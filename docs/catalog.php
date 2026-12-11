<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Internal\Monorepo;

require dirname(__DIR__) . '/vendor/autoload.php';

$monorepo = Monorepo::load(dirname(__DIR__));
$catalog = array_fill_keys(array_column(ComponentGroup::cases(), 'name'), []);

foreach ($monorepo->packages as $package) {
    if ($package->manifest->documentation === null) {
        continue;
    }

    $catalog[$package->manifest->documentation->group->name][] = [
        'dir' => $package->dir,
        'title' => preg_replace('/^Thesis /', '', $package->title),
        'icon' => $package->manifest->documentation->icon,
        'description' => $package->manifest->description,
    ];
}

echo json_encode((object) array_filter($catalog), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
