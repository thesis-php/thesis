<?php

declare(strict_types=1);

use Thesis\Monorepo\ComponentGroup;
use Thesis\Monorepo\Internal\Monorepo;

require dirname(__DIR__) . '/vendor/autoload.php';

$monorepo = Monorepo::load(dirname(__DIR__));
$catalog = array_fill_keys(array_column(ComponentGroup::cases(), 'name'), []);
$usedBy = [];

foreach ($monorepo->packages as $package) {
    foreach ($monorepo->packagesIn($package->manifest->runtimeConstraints) as $dependency) {
        $usedBy[$dependency][] = [
            'name' => $package->name,
            'url' => $package->manifest->documentation === null
                ? "https://github.com/thesis-php/thesis/tree/main/{$package->path}"
                : "/{$package->dir}/",
        ];
    }
}

foreach ($monorepo->packages as $package) {
    if ($package->manifest->documentation === null) {
        continue;
    }

    $catalog[$package->manifest->documentation->group->name][] = [
        'dir' => $package->dir,
        'title' => preg_replace('/^Thesis /', '', $package->title),
        'icon' => $package->manifest->documentation->icon,
        'description' => $package->manifest->description,
        'usedBy' => $usedBy[$package->dir] ?? [],
    ];
}

echo json_encode((object) array_filter($catalog), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
