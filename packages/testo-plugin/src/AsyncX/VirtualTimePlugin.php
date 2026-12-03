<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin\AsyncX;

use Internal\Container\Container;
use Testo\Common\PluginConfigurator;
use Testo\Pipeline\InterceptorCollector;
use Thesis\TestoPlugin\AsyncX\Internal\EventLoopInterceptor;
use Thesis\TestoPlugin\AsyncX\Internal\VirtualTimeInterceptor;

/**
 * Runs every test of the suite as {@see VirtualTime} does. A test that has the attribute as well is not wrapped twice.
 *
 * @api
 */
final readonly class VirtualTimePlugin implements PluginConfigurator
{
    #[\Override]
    public function configure(Container $container): void
    {
        $interceptor = new EventLoopInterceptor(new VirtualTime(), $container->get(VirtualTimeInterceptor::class));
        $container->get(InterceptorCollector::class)->addInterceptor($interceptor);
    }
}
