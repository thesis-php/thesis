<?php

declare(strict_types=1);

namespace Thesis\Http\Server;

use Psr\Log\LoggerInterface;
use Thesis\Dispatcher\Subscriber;
use function Thesis\Time\toMsFloat;

/**
 * @api
 */
final readonly class AccessLog implements Subscriber
{
    public function __construct(
        private LoggerInterface $logger,
    ) {}

    public function listeners(): iterable
    {
        yield $this->started(...);
        yield $this->ended(...);
    }

    private function started(Event\RequestStarted $event): void
    {
        $this->logger->debug('Received {method} {path}', [
            'request_id' => $event->request->id,
            'method' => $event->request->method,
            'path' => $event->request->uri->getRawPath(),
        ]);
    }

    private function ended(Event\RequestEnded $event): void
    {
        $this->logger->info('{method} {path}', [
            'request_id' => $event->request->id,
            'method' => $event->request->method,
            'path' => $event->request->uri->getRawPath(),
            'status' => $event->status,
            'response_written' => $event->isResponseWritten,
            'duration_ms' => toMsFloat($event->duration),
        ]);
    }
}
