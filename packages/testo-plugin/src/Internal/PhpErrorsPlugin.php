<?php

declare(strict_types=1);

namespace Thesis\TestoPlugin\Internal;

use Internal\Container\Container;
use Testo\Common\PluginConfigurator;
use Testo\Pipeline\InterceptorCollector;

/**
 * Throws a PHP error that a test does not suppress (a warning, a notice, a deprecation) as \ErrorException
 * where it happens, in the test and in the fibers it starts alike: otherwise PHP only prints it, and the test passes.
 *
 * @internal
 */
final readonly class PhpErrorsPlugin implements PluginConfigurator
{
    public function configure(Container $container): void
    {
        $container->get(InterceptorCollector::class)->addInterceptor(PhpErrorsInterceptor::class);
    }
}
