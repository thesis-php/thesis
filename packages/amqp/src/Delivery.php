<?php

declare(strict_types=1);

namespace Thesis\Amqp;

use Thesis\Amqp\Internal\Protocol\BasicAck;
use Thesis\Amqp\Internal\Protocol\BasicNack;
use Thesis\Amqp\Internal\Protocol\BasicReject;
use Thesis\Async\Cancelled;

/**
 * A message from a consumer or from {@see Channel::get()}.
 *
 * It is settled once: the first of {@see ack()}, {@see nack()} and {@see reject()} counts, the later ones do nothing.
 * So `nack()` on a failure and `ack()` in `finally` is safe. A delivery of a `noAck` consumer is settled already.
 * A delivery covered by an earlier `multiple` settlement is settled too, as the server sees it.
 *
 * @api
 */
final class Delivery
{
    public readonly Message $message;

    public readonly string $exchange;

    public readonly string $routingKey;

    /**
     * @var non-negative-int
     */
    public readonly int $deliveryTag;

    /**
     * @var bool true if the broker marked the message as a redelivery
     */
    public readonly bool $isRedelivered;

    /**
     * @var ?string null for a delivery of {@see Channel::get()}
     */
    public readonly ?string $consumerTag;

    /**
     * @var bool true for a delivery with `noAck`
     */
    public private(set) bool $isSettled;

    /**
     * @internal
     * @param \Closure(BasicAck|BasicNack|BasicReject): void $settle
     * @param \Closure(Message, string): void $reply
     * @param non-negative-int $deliveryTag
     * @param bool $isRedelivered true if the broker marked the message as a redelivery
     * @param ?string $consumerTag null for a delivery of {@see Channel::get()}
     * @param bool $isSettled true for a delivery with `noAck`
     */
    public function __construct(
        private readonly \Closure $settle,
        private readonly \Closure $reply,
        Message $message,
        string $exchange,
        string $routingKey,
        int $deliveryTag,
        bool $isRedelivered,
        ?string $consumerTag,
        bool $isSettled,
    ) {
        $this->message = $message;
        $this->exchange = $exchange;
        $this->routingKey = $routingKey;
        $this->deliveryTag = $deliveryTag;
        $this->isRedelivered = $isRedelivered;
        $this->consumerTag = $consumerTag;
        $this->isSettled = $isSettled;
    }

    /**
     * @param bool $multiple every delivery of the channel up to this one, of any consumer of the channel
     * @throws AmqpException if the channel is closed: the server has requeued the message then
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function ack(bool $multiple = false): void
    {
        $this->settle(new BasicAck($this->deliveryTag, $multiple));
    }

    /**
     * @param bool $multiple every delivery of the channel up to this one, of any consumer of the channel
     * @param bool $requeue false to drop the message or to dead-letter it
     * @throws AmqpException if the channel is closed: the server has requeued the message then
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function nack(bool $multiple = false, bool $requeue = true): void
    {
        $this->settle(new BasicNack($this->deliveryTag, $multiple, $requeue));
    }

    /**
     * @param bool $requeue false to drop the message or to dead-letter it
     * @throws AmqpException if the channel is closed: the server has requeued the message then
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function reject(bool $requeue = true): void
    {
        $this->settle(new BasicReject($this->deliveryTag, $requeue));
    }

    /**
     * Publishes $message to the `replyTo` of this one through the default exchange, with its `correlationId`:
     * the answer of an RPC server. Does not settle the delivery.
     *
     * @throws \LogicException if this message has no `replyTo`
     * @throws AmqpException if publishing the reply fails
     * @throws \ValueError if a field cannot be encoded in AMQP
     * @throws Cancelled if cancellation interrupts the wait
     */
    public function reply(Message $message): void
    {
        $replyTo = $this->message->replyTo ?? throw new \LogicException('The message has no replyTo to reply to.');

        ($this->reply)(clone($message, ['correlationId' => $this->message->correlationId]), $replyTo);
    }

    /**
     * The delivery settles before the send. A second call sends nothing while the first call waits:
     * if the send fails, the delivery is not settled.
     *
     * @throws AmqpException
     */
    private function settle(BasicAck|BasicNack|BasicReject $method): void
    {
        if ($this->isSettled) {
            return;
        }

        $this->isSettled = true;

        try {
            ($this->settle)($method);
        } catch (\Throwable $exception) {
            $this->isSettled = false;

            throw $exception;
        }
    }
}
