<?php

declare(strict_types=1);

namespace Thesis\Http;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Http\BodyReader\File;
use Thesis\Http\BodyReader\Internal\FileReader;
use Thesis\Http\BodyReader\Internal\OpenedFile;
use Thesis\Io\ReadFailed;
use function Thesis\Async\checkpoint;

#[Test]
final class FileTest
{
    public static function yieldsAfterSixteenFileReadsInOneTick(): void
    {
        $reads = 0;
        $reading = new \Fiber(static function () use (&$reads) {
            $body = new File(__FILE__);

            try {
                for ($i = 0; $i < 17; ++$i) {
                    $body->read(1);
                    ++$reads;
                }
            } finally {
                $body->close();
            }
        });

        $reading->start();
        $firstTick = $reads;
        checkpoint();

        Assert::same($firstTick, 16);
        Assert::same($reads, 17);
        Assert::true($reading->isTerminated());
    }

    public static function getsTheSizeFromTheFileItStreams(): void
    {
        $body = new File(__FILE__);

        try {
            Assert::same($body->read(5), '<?php');
            Assert::same($body->size, filesize(__FILE__));
            $bytes = file_get_contents(__FILE__);
            \assert($bytes !== false);
            Assert::same($body->read(3), substr($bytes, 5, 3));
            Assert::same($body->read(PHP_INT_MAX), substr($bytes, 8));
            Assert::null($body->read(1));
        } finally {
            $body->close();
        }
    }

    public static function readsFromTheRequestedOffsetAndIdentifiesTheOpenedFile(): void
    {
        $stat = stat(__FILE__);
        \assert($stat !== false);
        $file = OpenedFile::open(__FILE__);
        $identity = [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']];
        Assert::same($file->identity, implode('-', $identity));
        Assert::same($file->modified, $stat['mtime']);
        Assert::same($file->readAt(2, 3), 'php');
        Assert::same($file->readAt(0, 2), '<?');
        @trigger_error('unrelated', E_USER_WARNING);
        Expect::exception(ReadFailed::class)->withMessage('The file ended before its declared length.');
        $file->readAt($file->size, 1);
    }

    public static function limitsEachFileReadToOneMebibyte(): void
    {
        $stream = tmpfile();
        \assert($stream !== false);
        $block = str_repeat('a', 1024 * 1024);
        fwrite($stream, $block . 'b');
        $file = new OpenedFile($stream, 'large file');
        $body = new class ($file, 0, $file->size) extends FileReader {};
        Assert::same($body->read(2 * 1024 * 1024), $block);
        Assert::same($body->read(2), 'b');
        Assert::null($body->read(1));
    }

    public static function rejectsADirectory(): void
    {
        @trigger_error('unrelated', E_USER_WARNING);
        Expect::exception(ReadFailed::class)->withMessage("Not a regular file: '" . __DIR__ . "'.");
        new File(__DIR__);
    }

    public static function reportsTheWarningWhenAFileReadFails(): void
    {
        $stream = tmpfile();
        \assert($stream !== false);
        fwrite($stream, 'invalid compressed data');
        rewind($stream);
        $file = new OpenedFile($stream, 'compressed file');
        stream_filter_append($stream, 'zlib.inflate', STREAM_FILTER_READ);
        Expect::exception(ReadFailed::class)->withMessage('zlib: data error');
        $file->readAt(0, 1);
    }

    public static function rejectsADescriptorWithoutStatInformation(): void
    {
        $stream = fopen('php://output', 'w');
        \assert($stream !== false);
        @trigger_error('unrelated', E_USER_WARNING);
        Expect::exception(ReadFailed::class)->withMessage("Cannot determine the size of file 'output'.");
        new OpenedFile($stream, 'output');
    }

    public static function rejectsADescriptorThatRefersToADirectory(): void
    {
        $stream = fopen(__DIR__, 'r');
        \assert($stream !== false);
        Expect::exception(ReadFailed::class)->withMessage("Cannot determine the size of file 'directory'.");
        new OpenedFile($stream, 'directory');
    }

    public static function streamsExecutableRegularFiles(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http-body-');
        \assert($path !== false);

        try {
            file_put_contents($path, 'abc');
            chmod($path, 0o755);
            Assert::same(new File($path)->read(3), 'abc');
        } finally {
            unlink($path);
        }
    }

    public static function anEmptyFileCannotBeCachedInTheSecondItChanges(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'http-body-');
        \assert($path !== false);

        try {
            do {
                $now = time();
                touch($path);
                $file = OpenedFile::open($path);
            } while (time() !== $now);
            Assert::same($file->size, 0);
            Assert::false($file->canCache);
        } finally {
            unlink($path);
        }
    }
}
