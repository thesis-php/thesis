<?php

declare(strict_types=1);

namespace Thesis\Async;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use function Thesis\Async\Tests\thrown;
use function Thesis\Time\sec;
use const Thesis\Async\Internal\LOOP;

#[Test]
final class ChannelTest
{
    public function cancellationBeforeAndAfterHandover(): void
    {
        $received = null;
        Tests\assertGroupCancelled(static function (Group $group) use (&$received) {
            /** @var Channel<string> $channel */
            $channel = new Channel(0);
            $first = $group->task($channel->receive(...));
            $second = $group->task(static function () use ($channel, &$received) {
                $received = $channel->receive();
            });
            checkpoint();
            $first->cancel();
            Assert::same($channel->trySend('value'), SendResult::Sent);
            $second->cancel();
            Assert::same($channel->trySend('extra'), SendResult::Full);
        });
        Assert::same($received, 'value');
    }

    public function bufferedSenderKeepsItsTurnAndCloseDrainsNull(): void
    {
        async(static function (Group $group) {
            /** @var Channel<?int> $channel */
            $channel = new Channel(1);
            $channel->send(1);
            $group->task(static fn() => $channel->send(null));
            checkpoint();
            Assert::same($channel->receive(), 1);
            Assert::same(\count($channel), 1);
            $reason = new \RuntimeException();
            $channel->close($reason);
            Assert::same($channel->tryReceive(false), null);
            Assert::same($channel->tryReceive(false), false);
            Assert::same(thrown($channel->receive(...)), $reason);
            Assert::same($channel->trySend(2), SendResult::Closed);
        });
    }

    public function valuesAreReceivedInOrderOfSending(): void
    {
        /** @var Channel<int> */
        $channel = new Channel(2);

        async(static function (Group $group) use ($channel) {
            $group->task(static function () use ($channel) {
                try {
                    for ($i = 1; $i <= 5; ++$i) {
                        $channel->send($i);
                    }
                } finally {
                    $channel->close();
                }
            });

            self::assertYields($channel, [1, 2, 3, 4, 5]);
        });

        self::assertHoldsNothing($channel);
    }

    public function iteratorHasListKeys(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(2);
        $channel->send('a');
        $channel->send('b');
        $channel->close();

        self::assertYields($channel, ['a', 'b']);
    }

    public function iterationBrokenOffTakesNothingMore(): void
    {
        /** @var Channel<int> */
        $channel = new Channel(3);
        $channel->send(1);
        $channel->send(2);
        $channel->send(3);
        $channel->close();
        $received = [];

        foreach ($channel as $value) {
            $received[] = $value;

            break;
        }

        Assert::same($received, [1]);

        self::assertYields($channel, [2, 3]);
    }

    public function iterationBrokenOffWhileWaitingCanBeResumed(): void
    {
        /** @var Channel<int> */
        $channel = new Channel(0);

        async(static function (Group $group) use ($channel) {
            $group->task(static function () use ($channel) {
                foreach ([1, 2, 3] as $value) {
                    $channel->send($value);
                }
                $channel->close();
            });

            $iterator = $channel->getIterator();

            foreach ($iterator as $value) {
                Assert::same($value, 1);

                break;
            }

            $iterator->next(); // the same generator goes on waiting for the next value

            foreach ([2, 3] as $expected) {
                Assert::true($iterator->valid());
                Assert::same($iterator->current(), $expected);
                $iterator->next();
            }
            Assert::false($iterator->valid());
        });
        self::assertHoldsNothing($channel);
    }

    public function sendWithRoomInBufferDoesNotWait(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);

        self::whenCancelled(static function () use ($channel) {
            $channel->send('value');
        });

        Assert::same($channel->receive(), 'value');
    }

    public function receiveOfBufferedValueDoesNotWait(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $channel->send('value');

        $value = null;
        self::whenCancelled(static function () use ($channel, &$value) {
            $value = $channel->receive();
        });

        Assert::same($value, 'value');
    }

    public function sendWaitsForRoom(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $channel->send('a');

        async(static function (Group $group) use ($channel) {
            $sender = $group->task(static fn() => $channel->send('b'));
            checkpoint();
            Assert::false($sender->isDone);

            Assert::same($channel->receive(), 'a');
            Assert::false($sender->isDone);
            checkpoint();
            Assert::true($sender->isDone);
            Assert::same($channel->receive(), 'b');
        });
    }

    public function receiveWaitsForValue(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        queue(static function () use ($channel) {
            $channel->trySend('value');
        });

        Assert::same($channel->receive(), 'value');
    }

    public function rendezvousSendWaitsForReceiver(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        async(static function (Group $group) use ($channel) {
            $sender = $group->task(static fn() => $channel->send('value'));
            checkpoint();
            Assert::false($sender->isDone);

            Assert::same($channel->receive(), 'value');
            Assert::false($sender->isDone);
        });
        self::assertHoldsNothing($channel);
    }

    public function rendezvousSendToWaitingReceiver(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        $value = async(static function (Group $group) use ($channel) {
            $receiver = $group->task($channel->receive(...));
            checkpoint();

            $channel->send('value');

            return $receiver->await();
        });

        Assert::same($value, 'value');
    }

    public function countsValuesInBuffer(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(2);
        $counts = [\count($channel)];
        $channel->send('a');
        $counts[] = \count($channel);
        $channel->send('b');
        $counts[] = \count($channel);
        $channel->receive();
        $counts[] = \count($channel);

        Assert::same($counts, [0, 1, 2, 1]);
        Assert::same($channel->capacity, 2);
    }

    public function doesNotCountValuesOfWaitingSenders(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        async(static function (Group $group) use ($channel) {
            $group->task(static fn() => $channel->send('value'));
            checkpoint();

            Assert::same(\count($channel), 0);
            Assert::same($channel->receive(), 'value');
        });
    }

    public function trySendWithoutRoomReturnsFull(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);

        Assert::same($channel->trySend('a'), SendResult::Sent);
        Assert::same($channel->trySend('b'), SendResult::Full);
        Assert::same($channel->receive(), 'a');
    }

    public function trySendOnRendezvousWithoutReceiverReturnsFull(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        Assert::same($channel->trySend('value'), SendResult::Full);
        self::assertHoldsNothing($channel);
    }

    public function trySendHandsValueToWaitingReceiver(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        $value = async(static function (Group $group) use ($channel) {
            $receiver = $group->task($channel->receive(...));
            checkpoint();

            Assert::same($channel->trySend('value'), SendResult::Sent);

            return $receiver->await();
        });

        Assert::same($value, 'value');
    }

    public function tryReceiveReturnsBufferedValuesInOrder(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(2);
        $channel->send('a');
        $channel->send('b');

        Assert::same($channel->tryReceive(), 'a');
        Assert::same($channel->tryReceive(), 'b');
    }

    public function tryReceiveOfEmptyChannelReturnsNull(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);

        Assert::null($channel->tryReceive());
        self::assertHoldsNothing($channel);
    }

    public function tryReceiveOfEmptyChannelReturnsDefault(): void
    {
        /** @var Channel<?string> */
        $channel = new Channel(1);
        $none = new \stdClass();
        $channel->send(null);

        Assert::null($channel->tryReceive($none));
        Assert::same($channel->tryReceive($none), $none);
    }

    public function tryReceiveDoesNotWaitInCancelledScope(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);

        $value = null;
        self::whenCancelled(static function () use ($channel, &$value) {
            $value = $channel->tryReceive('nothing');
        });

        Assert::same($value, 'nothing');
    }

    public function tryReceiveTakesValueOfWaitingRendezvousSender(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        async(static function (Group $group) use ($channel) {
            $sender = $group->task(static fn() => $channel->send('value'));
            checkpoint();

            Assert::same($channel->tryReceive(), 'value');
            $sender->await();
        });

        self::assertHoldsNothing($channel);
    }

    public function tryReceiveSkipsCancelledRendezvousSender(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        Tests\assertGroupCancelled(static function (Group $group) use ($channel) {
            $cancelled = $group->task(static fn() => $channel->send('cancelled'));
            checkpoint();

            $cancelled->cancel();

            Assert::null($channel->tryReceive());
        });

        self::assertHoldsNothing($channel);
    }

    public function tryReceiveLetsWaitingSenderIntoBuffer(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);

        async(static function (Group $group) use ($channel) {
            $channel->send('first');
            $sender = $group->task(static fn() => $channel->send('second'));
            checkpoint();

            Assert::same($channel->tryReceive(), 'first');
            $sender->await();
            Assert::same($channel->tryReceive(), 'second');
        });
    }

    public function tryReceiveDrainsBufferAfterCloseThenReturnsDefault(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $channel->send('value');
        $channel->close();

        Assert::same($channel->tryReceive(), 'value');
        Assert::null($channel->tryReceive());
        Assert::same($channel->tryReceive('nothing'), 'nothing');
        Assert::instanceOf(thrown($channel->receive(...)), ChannelClosed::class);
    }

    public function readmeBatchingKeepsLastBatchOfClosedChannel(): void
    {
        /** @var Channel<int> */
        $events = new Channel(250);
        $batches = [];
        $store = static function (array $batch) use (&$batches) {
            $batches[] = \count($batch);
        };

        foreach (range(1, 230) as $value) {
            $events->send($value);
        }
        $events->close();

        foreach ($events as $event) {
            Assert::same($event, 1 + 100 * \count($batches));
            $batch = [$event];

            while (\count($batch) < 100 && ($next = $events->tryReceive()) !== null) {
                $batch[] = $next;
            }

            $store($batch);
        }

        Assert::same($batches, [100, 100, 30]);
    }

    public function batchingStoresLastBatchBeforeReasonOfClose(): void
    {
        /** @var Channel<int> */
        $events = new Channel(10);
        $reason = new \RuntimeException('connection lost');
        $batches = [];

        foreach (range(1, 5) as $value) {
            $events->send($value);
        }
        $events->close($reason);

        $exception = thrown(static function () use ($events, &$batches) {
            foreach ($events as $event) {
                Assert::same($event, 1);
                $batch = [$event];

                while (\count($batch) < 100 && ($next = $events->tryReceive()) !== null) {
                    $batch[] = $next;
                }

                $batches[] = $batch;
            }
        });

        Assert::same($batches, [[1, 2, 3, 4, 5]]);
        Assert::same($exception, $reason);
    }

    public function receiversGetValuesInOrderOfArrival(): void
    {
        /** @var Channel<int> */
        $channel = new Channel(0);
        $log = [];

        async(static function (Group $group) use ($channel, &$log) {
            foreach (['a', 'b', 'c'] as $name) {
                $group->task(static function () use ($channel, $name, &$log) {
                    $log[] = $name . $channel->receive();
                });
            }
            checkpoint();

            for ($i = 1; $i <= 3; ++$i) {
                $channel->send($i);
            }
        });

        // Woken in one tick, the receivers may run in any order: what each one got tells the order of arrival.
        sort($log);
        Assert::same($log, ['a1', 'b2', 'c3']);
    }

    public function sendersAreTakenInOrderOfArrival(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);

        $received = async(static function (Group $group) use ($channel) {
            $channel->send('first');

            foreach (['a', 'b', 'c'] as $name) {
                $group->task(static function () use ($channel, $name) {
                    $channel->send($name);
                });
            }
            checkpoint();

            return [$channel->receive(), $channel->receive(), $channel->receive(), $channel->receive()];
        });

        Assert::same($received, ['first', 'a', 'b', 'c']);
    }

    public function receiveFromFullBufferLetsInOneWaitingSender(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $log = [];

        async(static function (Group $group) use ($channel, &$log) {
            $channel->send('first');

            foreach (['a', 'b'] as $name) {
                $group->task(static function () use ($channel, $name, &$log) {
                    $channel->send($name);
                    $log[] = 'sent ' . $name;
                });
            }
            checkpoint();

            $log[] = $channel->receive();
            checkpoint();
            $log[] = $channel->receive();
            checkpoint();
            $log[] = $channel->receive();
        });

        Assert::same($log, ['first', 'sent a', 'a', 'sent b', 'b']);
    }

    public function valueOfCancelledReceiverGoesToNextReceiver(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        async(static function (Group $group) use ($channel) {
            $cancelled = $group->task($channel->receive(...));
            $next = $group->task($channel->receive(...));
            checkpoint();

            $cancelled->cancel();
            $channel->send('value'); // the cancelled receiver is still in the queue: it has not run since

            Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);
            Assert::same($next->await(), 'value');
        });
    }

    public function valueOfCancelledReceiverGoesToBuffer(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);

        async(static function (Group $group) use ($channel) {
            $cancelled = $group->task($channel->receive(...));
            checkpoint();

            $cancelled->cancel();
            $channel->send('value');

            Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);
        });

        Assert::same($channel->receive(), 'value');
    }

    public function trySendSkipsCancelledReceiver(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        Tests\assertGroupCancelled(static function (Group $group) use ($channel) {
            $cancelled = $group->task($channel->receive(...));
            checkpoint();

            $cancelled->cancel();

            Assert::same($channel->trySend('value'), SendResult::Full);
        });

        self::assertHoldsNothing($channel);
    }

    public function receiverCancelledAfterHandoverKeepsValue(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);
        $received = null;

        async(static function (Group $group) use ($channel, &$received) {
            $receiver = $group->task(static function () use ($channel, &$received) {
                $received = $channel->receive();
                checkpoint();
            });
            checkpoint();

            $channel->send('value');
            $receiver->cancel();

            thrown($receiver->await(...));
        });

        Assert::same($received, 'value');
    }

    public function timeoutAroundReceiveDoesNotLoseValueSentWithTimer(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        $value = null;
        virtualTime(static function () use ($channel, &$value) {
            LOOP->scheduleAfter(sec(1), static function () use ($channel) {
                Assert::same($channel->trySend('value'), SendResult::Sent);
            });

            timeoutOr(sec(1), static function () use ($channel, &$value) {
                $value = $channel->receive();
            });
        });

        Assert::same($value, 'value');
    }

    public function cancelledSenderDoesNotDeliverValue(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $channel->send('first');

        $exception = virtualTime(static function () use ($channel) {
            $error = thrown(static fn() => timeout(sec(1), static fn() => $channel->send('second')));
            self::assertNoCallbacksLeft();

            return $error;
        });

        Assert::instanceOf($exception, TimedOut::class);
        self::assertHoldsNothing($channel);
        Assert::same($channel->receive(), 'first');
        Assert::same(\count($channel), 0);
    }

    public function cancelledRendezvousSenderDoesNotDeliverValue(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        async(static function (Group $group) use ($channel) {
            $cancelled = $group->task(static function () use ($channel) {
                $channel->send('cancelled');
            });
            $group->task(static function () use ($channel) {
                $channel->send('next');
            });
            checkpoint();

            $cancelled->cancel(); // the cancelled sender is still in the queue: it has not run since

            Assert::same($channel->receive(), 'next');
            Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);
        });

        self::assertHoldsNothing($channel);
    }

    public function cancelledSenderIsSkippedWhenBufferFreesUp(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);

        async(static function (Group $group) use ($channel) {
            $channel->send('first');
            $cancelled = $group->task(static function () use ($channel) {
                $channel->send('cancelled');
            });
            $group->task(static function () use ($channel) {
                $channel->send('next');
            });
            checkpoint();

            $cancelled->cancel();
            Assert::instanceOf(thrown($cancelled->await(...)), TaskCancelled::class);

            Assert::same($channel->receive(), 'first');
            Assert::same($channel->receive(), 'next');
        });

        self::assertHoldsNothing($channel);
        Assert::same(\count($channel), 0);
    }

    public function receiveIsCancellable(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);

        $exception = virtualTime(static function () use ($channel) {
            $error = thrown(static fn() => timeout(sec(1), $channel->receive(...)));
            self::assertNoCallbacksLeft();

            return $error;
        });

        Assert::instanceOf($exception, TimedOut::class);
        self::assertHoldsNothing($channel);
    }

    public function receiversDrainBufferAfterClose(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(2);
        $channel->send('a');
        $channel->send('b');
        $channel->close();

        Assert::same($channel->receive(), 'a');
        Assert::same($channel->receive(), 'b');
        Assert::instanceOf(thrown($channel->receive(...)), ChannelClosed::class);
    }

    public function closeWakesWaitingReceivers(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        async(static function (Group $group) use ($channel) {
            // Caught inside: a task that failed with ChannelClosed would fail the group and cancel the other one.
            $receivers = [
                $group->task(static fn() => thrown($channel->receive(...))),
                $group->task(static fn() => thrown($channel->receive(...))),
            ];
            checkpoint();

            $channel->close();

            foreach ($receivers as $receiver) {
                Assert::instanceOf($receiver->await(), ChannelClosed::class);
            }
        });

        self::assertHoldsNothing($channel);
    }

    public function closeEndsWaitingIterator(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);

        async(static function (Group $group) use ($channel) {
            $receiver = $group->task(static fn() => self::assertYields($channel, ['value']));
            checkpoint();

            $channel->send('value');
            $channel->close();

            $receiver->await();
        });
    }

    public function closeWakesWaitingSendersWithoutDeliveringTheirValues(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $channel->send('buffered');

        async(static function (Group $group) use ($channel) {
            $senders = [
                $group->task(static fn() => thrown(static fn() => $channel->send('a'))),
                $group->task(static fn() => thrown(static fn() => $channel->send('b'))),
            ];
            checkpoint();

            $channel->close();

            foreach ($senders as $sender) {
                Assert::instanceOf($sender->await(), ChannelClosed::class);
            }
        });

        self::assertHoldsNothing($channel);
        self::assertYields($channel, ['buffered']);
    }

    public function sendOnClosedChannelThrows(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $channel->close();

        Expect::exception(ChannelClosed::class)->withMessage('The channel is closed.');

        $channel->send('value');
    }

    public function trySendOnClosedChannelReturnsClosed(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $channel->close();

        Assert::same($channel->trySend('value'), SendResult::Closed);
        self::assertHoldsNothing($channel);
    }

    public function closeIsIdempotent(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $channel->send('value');
        $channel->close();
        $channel->close();

        self::assertYields($channel, ['value']);
    }

    public function isClosedOnlyAfterClose(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        Assert::false($channel->isClosed);

        $channel->close();

        Assert::true($channel->isClosed);
    }

    public function receiversGetReasonOfCloseAfterDrainingBuffer(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $reason = new \RuntimeException('connection lost');
        $channel->send('value');
        $channel->close($reason);

        Assert::same($channel->receive(), 'value');
        Assert::null($channel->tryReceive());
        Assert::same(thrown($channel->receive(...)), $reason);
    }

    public function closeWithReasonWakesWaitingReceiversWithIt(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);
        $reason = new \RuntimeException('connection lost');

        async(static function (Group $group) use ($channel, $reason) {
            $receiver = $group->task(static fn() => thrown($channel->receive(...)));
            checkpoint();

            $channel->close($reason);

            Assert::same($receiver->await(), $reason);
        });
    }

    public function iteratorThrowsReasonOfCloseAfterDrainingBuffer(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(2);
        $reason = new \RuntimeException('connection lost');
        $channel->send('a');
        $channel->send('b');
        $channel->close($reason);
        $received = [];

        $exception = thrown(static function () use ($channel, &$received) {
            foreach ($channel as $value) {
                Assert::true(\count($received) < 2);
                $received[] = $value;
            }
        });

        Assert::same($received, ['a', 'b']);
        Assert::same($exception, $reason);
    }

    public function sendersGetReasonOfCloseAsPrevious(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(0);
        $reason = new \RuntimeException('connection lost');

        async(static function (Group $group) use ($channel, $reason) {
            $sender = $group->task(static fn() => thrown(static fn() => $channel->send('waiting')));
            checkpoint();

            $channel->close($reason);

            $waiting = $sender->await();
            Assert::instanceOf($waiting, ChannelClosed::class);
            Assert::same($waiting->getPrevious(), $reason);
        });

        $late = thrown(static fn() => $channel->send('late'));
        Assert::instanceOf($late, ChannelClosed::class);
        Assert::same($late->getPrevious(), $reason);
    }

    public function closeWithoutReasonGivesChannelClosedWithoutPrevious(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $channel->close();

        Assert::null(thrown(static fn() => $channel->send('late'))->getPrevious());
    }

    public function laterCloseDoesNotReplaceReason(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $first = new \RuntimeException('first');
        $channel->close($first);
        $channel->close(new \RuntimeException('second'));

        Assert::same(thrown($channel->receive(...)), $first);
    }

    public function laterCloseWithReasonDoesNotTurnEndIntoFailure(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);
        $channel->close();
        $channel->close(new \RuntimeException('too late'));

        Assert::instanceOf(thrown($channel->receive(...)), ChannelClosed::class);
        self::assertYields($channel, []);
    }

    public function closeRejectsCancelled(): void
    {
        /** @var Channel<string> */
        $channel = new Channel(1);

        $exception = thrown(static fn() => $channel->close(new Cancelled()));

        Assert::instanceOf($exception, \ValueError::class);
        Assert::false($channel->isClosed);
    }

    public function nullAndTheInternalSentinelAreValues(): void
    {
        /** @var Channel<\stdClass|null> */
        $channel = new Channel(2);
        $channel->send(null);
        $channel->send(Internal\NULL_SENTINEL);
        $channel->close();

        self::assertYields($channel, [null, Internal\NULL_SENTINEL]);
    }

    public function channelHoldsNoWaitersAfterWaitsAreOver(): void
    {
        /** @var Channel<string> */
        $toReceive = new Channel(0);
        /** @var Channel<\stdClass> */
        $toSend = new Channel(0);
        $values = [new \stdClass(), new \stdClass()];

        Tests\assertGroupCancelled(static function (Group $group) use ($toReceive, $toSend, $values) {
            $handles = [
                $group->task($toReceive->receive(...)),
                $group->task($toReceive->receive(...)),
            ];

            foreach ($values as $value) {
                $handles[] = $group->task(static fn() => $toSend->send($value));
            }
            checkpoint();

            Assert::count(self::waiters($toReceive)['receivers'], 2);
            Assert::count(self::waiters($toSend)['senders'], 2);
            Assert::same(array_column(self::waiters($toSend)['senders'], 1), $values);

            foreach ($handles as $handle) {
                $handle->cancel();
            }
        });

        self::assertHoldsNothing($toReceive);
        self::assertHoldsNothing($toSend);

        Assert::same(\count($toSend), 0);
    }

    /**
     * @template T
     * @param Channel<T> $channel
     * @param list<T> $expected
     */
    private static function assertYields(Channel $channel, array $expected): void
    {
        $iterator = $channel->getIterator();

        foreach ($expected as $key => $value) {
            Assert::true($iterator->valid());
            Assert::same($iterator->key(), $key);
            Assert::same($iterator->current(), $value);
            $iterator->next();
        }
        Assert::false($iterator->valid());
    }

    /**
     * @template T
     * @param Channel<T> $channel
     */
    private static function assertHoldsNothing(Channel $channel): void
    {
        Assert::same(self::waiters($channel), ['receivers' => [], 'senders' => []]);
    }

    /**
     * @template T
     * @param Channel<T> $channel
     * @return array{receivers: array<mixed>, senders: array<mixed>}
     */
    private static function waiters(Channel $channel): array
    {
        return (fn() => [
            'receivers' => $this->receivers,
            'senders' => $this->senders,
        ])->call($channel);
    }

    private static function assertNoCallbacksLeft(): void
    {
        $idle = (fn() => $this->queue->isEmpty() && $this->timers->nextDeadline() === null)->call(LOOP);
        Assert::true($idle);
    }

    /**
     * @param \Closure(): void $body
     */
    private static function whenCancelled(\Closure $body): void
    {
        async(static function (Group $group) use ($body) {
            $task = $group->task(static function () use ($body) {
                try {
                    checkpoint();
                } finally {
                    $body();
                }
            });
            checkpoint();
            $task->cancel();
            Assert::instanceOf(thrown($task->await(...)), TaskCancelled::class);
        });
    }
}
