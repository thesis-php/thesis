<?php

declare(strict_types=1);

namespace Thesis\Amqp;

use Testo\Assert;
use Thesis\AsyncX\Group;
use function Thesis\AsyncX\async;
use function Thesis\AsyncX\shield;
use function Thesis\AsyncX\timeout;
use function Thesis\Time\sec;

/**
 * Runs a client of $config in $group against the next connection to $server, after a handshake.
 *
 * @return array{Client, FakePeer}
 */
function connect(Group $group, FakeServer $server, ?Config $config = null): array
{
    $peer = $group->task(static function () use ($server) {
        $peer = $server->accept();
        $peer->handshake();

        return $peer;
    });
    $client = new Client($config ?? $server->config());
    $client->start($group);

    return [$client, $peer->await()];
}

/**
 * Opens a channel of $client that $peer answers.
 *
 * @return array{Channel, int<1, 65535>}
 */
function openChannel(Group $group, Client $client, FakePeer $peer): array
{
    $id = $group->task($peer->openChannel(...));
    $channel = $client->channel();

    return [$channel, $id->await()];
}

/**
 * What $fn throws, for a test that goes on after the failure or awaits it from a task: a task that throws
 * fails its group.
 * When the exception is the only outcome, use Expect::exception() instead.
 *
 * @param callable(): mixed $fn
 */
function thrown(callable $fn): \Throwable
{
    try {
        $fn();
    } catch (\Throwable $exception) {
        return $exception;
    }

    Assert::fail('Nothing was thrown.');
}

/**
 * Closes $client gracefully, $peer agreeing.
 */
function stopClient(Group $group, Client $client, FakePeer $peer): void
{
    $group->task($peer->acceptClose(...));
    $client->stop();
}

/**
 * Runs $test with a client of the RabbitMQ of compose.yaml (`make up`), closed afterwards.
 *
 * @param callable(Client, Group): void $test
 */
function withRabbitMq(callable $test): void
{
    $uri = getenv('AMQP_URI');
    $config = Config::fromUri(\is_string($uri) && $uri !== '' ? $uri : 'amqp://thesis:thesis@localhost:5672/');
    $client = new Client($config);

    async(static function (Group $group) use ($client, $test) {
        $client->start($group);

        try {
            $test($client, $group);
        } finally {
            shield(static fn() => timeout(sec(5), $client->stop(...)));
        }
    });
}
