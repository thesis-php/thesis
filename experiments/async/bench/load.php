<?php

declare(strict_types=1);

function loadGroup(string $address, int $width, int $depth, string $pattern, int $until): array
{
    $get = "GET / HTTP/1.1\r\nHost: localhost\r\n\r\n";
    $post = "POST / HTTP/1.1\r\nHost: localhost\r\nContent-Length: 2\r\n\r\nok";
    $chunked = "POST / HTTP/1.1\r\nHost: localhost\r\nTransfer-Encoding: chunked\r\n\r\n2\r\nok\r\n0\r\n\r\n";
    $inputs = $pattern === 'post' ? [$post, $chunked] : ($pattern === 'get' ? [$get] : [$get, $post, $chunked]);
    $sockets = [];
    for ($i = 0; $i < $width; ++$i) {
        $sockets[] = connectTo($address);
        $requests[] = str_repeat($inputs[$i % count($inputs)], $depth);
    }
    $begin = $until - 2_000_000_000;
    $latencies = [];
    $start = [];
    do {
        for ($i = 0; $i < $width; ++$i) {
            $start[$i] = hrtime(true);
            check(fwrite($sockets[$i], $requests[$i]) === strlen($requests[$i]));
        }
        foreach ($sockets as $index => $socket) {
            for ($j = 0; $j < $depth; ++$j) {
                readReply($socket, true);
            }
            $end = hrtime(true);
            if ($start[$index] >= $begin && $end <= $until) {
                $latencies[] = ($end - $start[$index]) / 1000;
            }
        }
    } while (hrtime(true) < $until);
    sort($latencies);
    $samples = count($latencies);
    check($samples > 0);

    return [
        'depth' => $depth,
        'rps' => $samples * $depth / 2,
        'p99' => $latencies[(int) ceil($samples * 0.99) - 1],
        'p50' => $latencies[(int) floor($samples * 0.5)],
    ];
}

$address = receive();
$pattern = $argv[5];
$start = sample('g');
$until = hrtime(true) + 2_600_000_000;
if ($pattern === 'mixed') {
    [$input, $output] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $generator = pcntl_fork();
    check($generator !== -1);
    if ($generator === 0) {
        fclose($input);
        fclose($parent);
        check(pcntl_setcpuaffinity(null, [(int) getenv('LAB_GENERATOR_CPU')]));
        $piped = loadGroup($address, $count, 16, $pattern, $until);
        fwrite($output, json_encode($piped, JSON_THROW_ON_ERROR) . "\n");
        exit(0);
    }
    fclose($output);
}
$single = loadGroup($address, $count, 1, $pattern, $until);
if ($pattern === 'mixed') {
    $piped = json_decode(fgets($input), true, flags: JSON_THROW_ON_ERROR);
    pcntl_waitpid($generator, $status);
    check($status === 0);
}
$end = sample();
check(fwrite($parent, 'q') === 1);
$total = $end['requests'] - $start['requests'];
emit([
    'pattern' => $pattern, 'single' => $single, 'pipe' => $piped ?? null,
    'cpu' => ($end['cpu'] - $start['cpu']) / $total,
    'app' => ($end['app'] - $start['app']) / $total,
    'gc' => $end['gc'] - $start['gc'],
    'runs' => $end['runs'] - $start['runs'],
    'total' => $total,
]);
