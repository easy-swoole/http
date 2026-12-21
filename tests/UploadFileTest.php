<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\Exception\FileException;
use EasySwoole\Http\Message\UploadFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UploadFileTest extends TestCase
{
    private string $dir;
    private string $source;
    private string $target;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/http-upload-' . bin2hex(random_bytes(10));
        mkdir($this->dir);
        $this->source = $this->dir . '/source';
        $this->target = $this->dir . '/target';
        file_put_contents($this->source, 'ABCDEF');
        file_put_contents($this->target, 'OLD');
    }

    protected function tearDown(): void
    {
        foreach (new \FilesystemIterator($this->dir) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public static function sizes(): iterable
    {
        foreach ([0, 1, 1048575, 1048576, 1048577, 2097175] as $size) {
            yield [$size, $size];
        }
        yield [6, null];
    }

    #[DataProvider('sizes')]
    public function testFullCopyPreservesSourceAndClosesStream(int $size, ?int $declared): void
    {
        file_put_contents($this->source, str_repeat('0', $size));
        $file = new UploadFile($this->source, $declared, UPLOAD_ERR_OK, 'demo.txt', 'text/plain');
        $stream = $file->getStream();
        $stream->read(2);
        $file->moveTo($this->target);
        $this->assertSame($size, filesize($this->target));
        $this->assertFileEquals($this->source, $this->target);
        $this->assertFalse($stream->isReadable());
        $this->assertSame($declared, $file->getSize());
        $this->assertSame('demo.txt', $file->getClientFilename());
        $this->assertSame('text/plain', $file->getClientMediaType());
        $this->assertSame(UPLOAD_ERR_OK, $file->getError());
        try {
            $file->getStream();
            $this->fail('Reopened a moved upload');
        } catch (FileException) {
            $this->assertSame($this->source, $file->getTempName());
        }
        $this->expectException(FileException::class);
        $file->moveTo($this->target . '.copy');
    }

    public static function wrongSizes(): array
    {
        return [[6, 0], [6, 4], [6, 8], [1048577, 1048576], [1048576, 1048577]];
    }

    #[DataProvider('wrongSizes')]
    public function testMismatchLeavesOriginalAndCleansUp(int $actual, int $declared): void
    {
        file_put_contents($this->source, str_repeat('a', $actual));
        $file = new UploadFile($this->source, $declared, UPLOAD_ERR_OK);
        try {
            $file->moveTo($this->target);
            $this->fail('Must detect a short or oversized source');
        } catch (FileException) {
            $this->assertOriginal();
            $this->assertTrue($file->getStream()->isReadable());
        }
    }

    private function assertOriginal(): void
    {
        $this->assertSame('OLD', file_get_contents($this->target));
        $this->assertSame(['.', '..', 'source', 'target'], scandir($this->dir));
    }

    public function testSourceModifiedAfterOpeningIsCheckedDuringCopy(): void
    {
        $file = new UploadFile($this->source, 6, UPLOAD_ERR_OK);
        $stream = $file->getStream();
        file_put_contents($this->source, 'ABC');
        try {
            $file->moveTo($this->target);
            $this->fail('Expected short copy');
        } catch (FileException) {
            $this->assertOriginal();
            $this->assertSame($stream, $file->getStream());
        }
        file_put_contents($this->source, 'REPAIR');
        $file->moveTo($this->target);
        $this->assertSame('REPAIR', file_get_contents($this->target));
    }

    public function testUploadErrorFailsBeforeOpeningEitherFile(): void
    {
        $file = new UploadFile('', 1, UPLOAD_ERR_PARTIAL);
        foreach ([fn () => $file->moveTo($this->target), fn () => $file->getStream()] as $operation) {
            try {
                $operation();
                $this->fail('Expected upload error');
            } catch (FileException $e) {
                $this->assertSame(UPLOAD_ERR_PARTIAL, $e->getCode());
                $this->assertOriginal();
            }
        }
    }

    private function assertOpenFailure(UploadFile $file, string $destination, string $expectedPath): void
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];
            return true;
        }, E_WARNING);
        try {
            $file->moveTo($destination);
            $this->fail('Expected an open failure');
        } catch (FileException) {
            $this->assertCount(1, $warnings);
            [$level, $message] = $warnings[0];
            $this->assertSame(E_WARNING, $level);
            $this->assertStringContainsString('fopen(' . $expectedPath, $message);
        } finally {
            restore_error_handler();
        }
    }

    public function testMissingSourceCanBeRetried(): void
    {
        $path = $this->dir . '/later';
        $file = new UploadFile($path, 2, 0);
        $this->assertOpenFailure($file, $this->target, $path);
        $this->assertOriginal();
        file_put_contents($path, 'ok');
        $file->moveTo($this->target);
        $this->assertSame('ok', file_get_contents($this->target));
    }

    public function testWarningHandlerExceptionPropagatesAfterTemporaryFileCleanup(): void
    {
        $source = $this->dir . '/later';
        $file = new UploadFile($source, 2, UPLOAD_ERR_OK);
        foreach ([new \ErrorException('read failed'), new \LogicException('custom handler')] as $original) {
            set_error_handler(static function () use ($original): never {
                throw $original;
            }, E_WARNING);
            try {
                $file->moveTo($this->target);
                $this->fail('Expected the error handler to interrupt the upload');
            } catch (\Exception $error) {
                $this->assertSame($original, $error);
            } finally {
                restore_error_handler();
            }
            $this->assertOriginal();
        }

        file_put_contents($source, 'ok');
        $file->moveTo($this->target);
        $this->assertSame('ok', file_get_contents($this->target));
    }

    public function testCleanupFailurePreservesOriginalExceptionAndAllowsRetry(): void
    {
        $source = $this->dir . '/later';
        $file = new UploadFile($source, 2, UPLOAD_ERR_OK);
        $original = new FileException('Cannot open source');
        set_error_handler(function (int $level, string $message) use ($original, $source): never {
            if (str_contains($message, 'fopen(' . $source)) {
                // Simulate another process removing the intermediate file before cleanup.
                $temporary = glob($this->dir . '/.upload-*');
                $this->assertCount(1, $temporary);
                unlink($temporary[0]);
                throw $original;
            }
            throw new \ErrorException($message, 0, $level);
        }, E_WARNING);
        try {
            $file->moveTo($this->target);
            $this->fail('Expected the original failure');
        } catch (FileException $error) {
            $this->assertSame($original, $error);
            $this->assertInstanceOf(\ErrorException::class, $error->getPrevious());
            $this->assertStringContainsString('unlink(', $error->getPrevious()->getMessage());
        } finally {
            restore_error_handler();
        }

        $this->assertOriginal();
        file_put_contents($source, 'ok');
        $file->moveTo($this->target);
        $this->assertSame('ok', file_get_contents($this->target));
    }

    public function testInvalidDestinationDoesNotRewindOrCreateDirectories(): void
    {
        $file = new UploadFile($this->source, 6, 0);
        $stream = $file->getStream();
        $stream->read(2);
        symlink($this->target, $this->dir . '/link');
        symlink($this->dir . '/missing', $this->dir . '/dangling');
        $this->assertOpenFailure($file, $this->dir . '/missing/x', $this->dir . '/missing/');
        $this->assertSame(2, $stream->tell());
        foreach (['/link', '/dangling', ''] as $path) {
            try {
                $file->moveTo($this->dir . $path);
                $this->fail('Invalid target accepted');
            } catch (FileException) {
                $this->assertSame(2, $stream->tell());
            }
        }
        $this->assertDirectoryDoesNotExist($this->dir . '/missing');
        $this->assertSame('OLD', file_get_contents($this->target));
        $file->moveTo($this->target);
        $this->assertSame('ABCDEF', file_get_contents($this->target));
    }

    public function testCallerClosedStreamIsNotReopened(): void
    {
        $file = new UploadFile($this->source, 6, 0);
        $file->getStream()->close();
        try {
            $file->moveTo($this->target);
            $this->fail('Closed stream should fail');
        } catch (\RuntimeException $error) {
            $this->assertNotInstanceOf(FileException::class, $error);
            $this->assertOriginal();
        }
    }

    public function testEmptyPathIsInvalid(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new UploadFile($this->source, 6, 0))->moveTo('');
    }

    public function testNegativeSizeIsInvalid(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new UploadFile('missing', -1, 0);
    }
}
