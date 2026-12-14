<?php

declare(strict_types=1);

use Io\Poll\Context;
use Io\Poll\Event;
use Thesis\Async\Deferred;
use Thesis\Async\Group;
use Thesis\Async\StreamWatcher;
use function Thesis\Async\async;
use function Thesis\Async\checkpoint;

require __DIR__ . '/common.php';
pin(1);
gc_disable();

function burst(int $count, bool $raw): array
{
    $run = static function (?Group $group = null) use ($count, $raw) {
        $method = $GLOBALS['spawn'] ? 'spawn' : 'task';
        $jobs = [];
        $body = $raw ? static fn() => Fiber::suspend() : checkpoint(...);
        gc_collect_cycles();
        $base = memory_get_usage();
        $rss = rss();
        $start = hrtime(true);
        if ($raw) {
            for ($i = 0; $i < $count; ++$i) {
                $jobs[] = new Fiber($body);
            }
        } else {
            for ($i = 0; $i < $count; ++$i) {
                $group->$method($body);
            }
        }
        $queued = hrtime(true);
        $queueBytes = (memory_get_usage() - $base) / $count;
        if ($raw) {
            foreach ($jobs as $job) {
                $job->start();
            }
            unset($job);
        } else {
            checkpoint();
        }
        $parked = hrtime(true);
        $bytes = (memory_get_usage() - $base) / $count;
        $resident = (rss() - $rss) / $count;
        $pass = collect();
        if (!$raw) {
            $group->$method(static fn() => null);
        }
        $one = collect();
        $startDrain = hrtime(true);
        if ($raw) {
            foreach ($jobs as $job) {
                $job->resume();
            }
            unset($job, $jobs);
        } else {
            checkpoint();
        }
        $end = hrtime(true);

        return compact('queueBytes', 'bytes', 'resident', 'pass', 'one') + [
            'enqueue' => ($queued - $start) / $count,
            'park' => ($parked - $queued) / $count,
            'drain' => ($end - $startDrain) / $count,
            'after' => memory_get_usage() - $base,
        ];
    };

    return $raw ? $run() : async($run);
}

function cancelBurst(int $count, bool $raw): array
{
    $run = static function (?Group $group = null) use ($count, $raw) {
        $method = $GLOBALS['spawn'] ? 'spawn' : 'task';
        $gate = new Deferred();
        $jobs = [];
        $body = static function () {
            try {
                Fiber::suspend();
            } catch (RuntimeException) {
            }
        };
        $wait = $gate->await(...);
        if ($raw) {
            for ($i = 0; $i < $count; ++$i) {
                $jobs[] = $job = new Fiber($body);
                $job->start();
            }
        } else {
            for ($i = 0; $i < $count; ++$i) {
                $group->daemon($wait);
            }
            checkpoint();
        }
        gc_collect_cycles();
        $start = hrtime(true);
        if ($raw) {
            foreach ($jobs as $job) {
                $job->throw(new RuntimeException());
            }
            unset($job, $jobs);
        } else {
            $group->cancelChildren();
            $sent = hrtime(true);
            checkpoint();
        }
        $end = hrtime(true);

        return [
            'cancel' => ($end - $start) / $count,
            'signal' => isset($sent) ? ($sent - $start) / $count : null,
        ];
    };

    return $raw ? $run() : async($run);
}

function hot(bool $raw, int $width, int $rounds): array
{
    $result = [];
    foreach (['short', 'checkpoint'] as $name) {
        $run = static function (?Group $group = null) use ($name, $width, $rounds, $raw) {
        $method = $GLOBALS['spawn'] ? 'spawn' : 'task';
            $body = static fn() => null;
            $workers = [];
            if ($name === 'checkpoint') {
                $body = static function () use ($rounds, $raw) {
                    if ($raw) {
                        for ($i = 0; $i < $rounds; ++$i) {
                            Fiber::suspend();
                        }
                    } else {
                        for ($i = 0; $i < $rounds; ++$i) {
                            checkpoint();
                        }
                    }
                };
                for ($i = 0; $i < $width; ++$i) {
                    if ($raw) {
                        $workers[] = $worker = new Fiber($body);
                        $worker->start();
                    } else {
                        $group->$method($body);
                    }
                }
                if (!$raw) {
                    checkpoint();
                }
            }

            $start = hrtime(true);
            for ($i = 0; $i < $rounds; ++$i) {
                if ($name === 'short') {
                    if ($raw) {
                        for ($j = 0; $j < $width; ++$j) {
                            new Fiber($body)->start();
                        }
                    } else {
                        for ($j = 0; $j < $width; ++$j) {
                            $group->$method($body);
                        }
                        checkpoint();
                    }
                } elseif ($raw) {
                    foreach ($workers as $worker) {
                        $worker->resume();
                    }
                } else {
                    checkpoint();
                }
            }

            return (hrtime(true) - $start) / ($rounds * $width);
        };
        $result[$name] = $raw ? $run() : async($run);
    }

    return $result;
}

function io(bool $raw, int $rounds): float
{
    [$in, $out] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    stream_set_blocking($in, false);
    check(fwrite($out, 'x') === 1);
    $watch = new StreamWatcher($in, true);
    $poll = new Context();
    $body = static function () use ($rounds, $raw, $watch, $poll, $in) {
        if ($raw) {
            for ($i = 0; $i < $rounds; ++$i) {
                $entry = $poll->add(new StreamPollHandle($in), [Event::Read, Event::EdgeTriggered]);
                Fiber::suspend();
                $entry->remove();
            }
        } else {
            for ($i = 0; $i < $rounds; ++$i) {
                check($watch->readable());
            }
        }
    };
    $start = hrtime(true);
    if ($raw) {
        $worker = new Fiber($body);
        $worker->start();
        while (!$worker->isTerminated()) {
            check(count($poll->wait(null)) === 1);
            $worker->resume();
        }
    } else {
        async($body);
    }
    $elapsed = hrtime(true) - $start;
    $watch->close();
    fclose($in);
    fclose($out);

    return $elapsed / $rounds;
}

if (($argv[3] ?? null) === 'io') {
    io($raw, 1000);
    emit(['io' => io($raw, $count)]);
    exit;
}
burst(8, $raw);
cancelBurst(8, $raw);
io($raw, 100);
hot($raw, 1, 32);
emit(burst($count, $raw) + cancelBurst($count, $raw) + hot($raw, 64, 1024) + ['io' => io($raw, 10_000)]);
