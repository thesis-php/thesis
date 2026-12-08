<?php

declare(strict_types=1);

// Private probe protocol on the inherited Unix socket. Only the parent supplies commands.
$socket = fopen('php://fd/3', 'r+');
$files = [];
$next = 0;

while (($command = fgets($socket)) !== false) {
    [$operation, $id, $offset, $length, $pause] = json_decode($command, true, flags: JSON_THROW_ON_ERROR);
    $status = '+';

    try {
        switch ($operation) {
            case 'open':
                $file = @fopen($argv[1], 'rb');
                if ($file === false || ($stat = fstat($file)) === false) {
                    throw new RuntimeException('Cannot open or stat the fixture.');
                }
                $files[++$next] = $file;
                $reply = json_encode(['id' => $next, 'size' => $stat['size'], 'inode' => $stat['ino']], JSON_THROW_ON_ERROR);
                break;
            case 'read':
                $file = $files[$id] ?? throw new RuntimeException('Closed file.');
                if ($length < 1 || $length > 1024 * 1024 || fseek($file, $offset) !== 0) {
                    throw new RuntimeException('Invalid read.');
                }
                if ($pause > 0) {
                    usleep($pause);
                }
                $reply = fread($file, $length);
                if ($reply === false) {
                    throw new RuntimeException('File read failed.');
                }
                break;
            case 'close':
                fclose($files[$id] ?? throw new RuntimeException('Closed file.'));
                unset($files[$id]);
                $reply = '';
                break;
            case 'count':
                $reply = (string) count($files);
                break;
            default:
                throw new RuntimeException('Unknown command.');
        }
    } catch (Throwable $error) {
        $status = '-';
        $reply = $error->getMessage();
    }

    $frame = $status . pack('N', strlen($reply)) . $reply;
    for ($sent = 0; $sent < strlen($frame); $sent += $written) {
        $written = fwrite($socket, substr($frame, $sent));
        if (!$written) {
            exit(1);
        }
    }
}
