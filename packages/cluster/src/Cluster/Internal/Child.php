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
     */
    public static function launch(Group $group, array $command, Distribution $distribution, ?int $cpu): self
    {
        try {
            [$parent, $child] = self::pair();
            $descriptors = [3 => $child];
            $channel = null;

            try {
                if ($distribution === Distribution::RoundRobin) {
                    [$sender, $descriptors[4]] = self::pair();
                    $channel = new SocketChannel($sender);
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

            return new self($process, new Stream($parent), $channel);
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

    private function __construct(
        public Process $process,
        public Stream $control,
        public ?SocketChannel $channel,
    ) {}

    /**
     * @param non-negative-int $index
     * @param positive-int $backlog
     */
    public function start(int $index, InetAddress $address, int $backlog, bool $noDelay): InetAddress
    {
        $mode = $this->channel === null ? Distribution::ReusePort : Distribution::RoundRobin;

        try {
            $this->control->write("{$index} {$mode->value} {$address} {$backlog} " . (int) $noDelay . "\n");
            $reply = new Buffer();
            $reply->fill($this->control, 3);
            $ready = $reply->read(1);
            $port = $reply->readUint16();
        } catch (IoException $error) {
            throw new ClusterException("Worker {$index} did not report readiness.", previous: $error);
        }

        if ($ready !== 'R' || $port === 0 || ($address->port !== 0 && $address->port !== $port)) {
            throw new ClusterException("Invalid readiness reply from worker {$index}.");
        }

        return new InetAddress($address->ip, $port);
    }

    public function close(): void
    {
        $this->control->close();
        $this->channel?->close();
    }
}
