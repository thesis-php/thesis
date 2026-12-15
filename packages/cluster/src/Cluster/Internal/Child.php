<?php

declare(strict_types=1);

namespace Thesis\Cluster\Internal;

use Thesis\Async\Group;
use Thesis\Cluster\ClusterException;
use Thesis\Cluster\Distribution;
use Thesis\Io\Buffer;
use Thesis\Io\IoException;
use Thesis\Io\Stream;
use Thesis\Net\InetAddress;
use Thesis\Net\SocketChannel;
use Thesis\Process;
use function Thesis\exceptionally;

/**
 * @internal
 */
final readonly class Child
{
    /**
     * @param non-empty-list<string> $command
     * @param positive-int $listeners
     */
    public static function launch(
        Group $group,
        array $command,
        Distribution $distribution,
        int $listeners,
        ?int $cpu,
    ): self {
        try {
            [$parent, $child] = self::pair();
            $descriptors = [3 => $child];
            $channels = [];

            try {
                if ($distribution !== Distribution::ReusePort) {
                    for ($index = 0; $index < $listeners; ++$index) {
                        $fd = 4 + $index;
                        \assert($fd <= 2_147_483_647);
                        [$sender, $descriptors[$fd]] = self::pair();
                        $channels[] = new SocketChannel($sender);
                    }
                }

                $process = Process::start($group, $command, $descriptors);
            } finally {
                foreach ($descriptors as $descriptor) {
                    @fclose($descriptor);
                }
            }

            if ($cpu !== null) {
                exceptionally(static fn() => pcntl_setcpuaffinity($process->pid, [$cpu]));
            }

            return new self($process, new Stream($parent, unbuffered: true), $channels, $distribution);
        } catch (\ErrorException $error) {
            throw new ClusterException($error->getMessage(), previous: $error);
        }
    }

    /**
     * @return array{resource, resource}
     */
    private static function pair(): array
    {
        /** @var array{resource, resource} */
        $pair = exceptionally(static fn() => stream_socket_pair(
            domain: STREAM_PF_UNIX,
            type: STREAM_SOCK_STREAM,
            protocol: STREAM_IPPROTO_IP,
        ));

        return $pair;
    }

    /**
     * @param list<SocketChannel> $channels one per listener in bind order, empty for port sharing
     */
    private function __construct(
        public Process $process,
        public Stream $control,
        public array $channels,
        private Distribution $distribution,
    ) {}

    /**
     * @param non-negative-int $index
     * @param non-empty-list<InetAddress> $addresses
     * @param positive-int $backlog
     * @return non-empty-list<InetAddress>
     */
    public function start(int $index, array $addresses, int $backlog, bool $noDelay): array
    {
        $mode = $this->distribution->value;
        $bind = implode(',', $addresses);

        try {
            $this->control->write("{$index} {$mode} {$bind} {$backlog} " . (int) $noDelay . "\n");
            $reply = new Buffer();
            $reply->fill($this->control, 1 + 2 * \count($addresses));
            $ready = $reply->read(1);

            foreach ($addresses as $offset => $address) {
                $port = $reply->readUint16();

                if ($ready !== 'R' || $port === 0 || ($address->port !== 0 && $address->port !== $port)) {
                    throw new ClusterException("Invalid readiness reply from worker {$index}.");
                }

                $addresses[$offset] = new InetAddress($address->ip, $port);
            }
        } catch (IoException $error) {
            throw new ClusterException("Worker {$index} did not report readiness.", previous: $error);
        }

        return $addresses;
    }

    public function requestStop(): void
    {
        if ($this->distribution === Distribution::LeastConnections) {
            // Keep the reverse direction open while the worker cancels its report writer.
            $this->control->write('S');
        } else {
            $this->control->close();
        }
    }

    public function close(): void
    {
        $this->control->close();

        foreach ($this->channels as $channel) {
            $channel->close();
        }
    }
}
