<?php

declare(strict_types=1);

namespace Thesis\Cluster\Internal;

use Thesis\Async\Deferred;
use Thesis\Io\Stream;

/**
 * @internal
 */
final class CloseReports
{
    private int $pending = 0;

    /**
     * @var Deferred<null>
     */
    private Deferred $ready;

    public function __construct()
    {
        $this->ready = new Deferred();
    }

    /**
     * A socket can close in a destructor. Only wake the writer here.
     *
     * @return \Closure(): void
     */
    public function onClose(): \Closure
    {
        return function (): void {
            if (++$this->pending === 1) {
                $this->ready->complete(null);
            }
        };
    }

    public function send(Stream $control): never
    {
        while (true) {
            $this->ready->await();
            $count = $this->pending;
            // A write can suspend while more sockets close.
            $this->pending = 0;
            $this->ready = new Deferred();
            $control->write(pack('N', $count));
        }
    }

    private function __clone() {}
}
