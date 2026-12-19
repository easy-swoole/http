<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\Exception\FileException;
use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\Message\UploadFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UploadFileTest extends TestCase
{
    public function testUnknownAndDecimalSizesSupportRepeatedCopies(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'upload-source-');
        $target = $source . '-target';
        file_put_contents($source, 'data');
        try {
            foreach ([null, '4', '004'] as $size) {
                $upload = new UploadFile($source, $size, '0');
                $upload->moveTo($target);
                $upload->moveTo($target);
                $this->assertSame('data', file_get_contents($target));
                $this->assertSame('data', (string) $upload->getStream());
                $this->assertSame($size, $upload->getSize());
            }
        } finally {
            unlink($source);
            if (is_file($target)) {
                unlink($target);
            }
        }
    }

    public function testInvalidSizeRejectedBeforeSourceIsOpened(): void
    {
        foreach (['', '1.0', '-1', '4abc', PHP_INT_MAX . '0', false] as $size) {
            try {
                (new UploadFile('missing', $size, 0))->moveTo('unused');
                $this->fail('Invalid upload size accepted');
            } catch (FileException $error) {
                $this->assertSame('Unable to retrieve stream', $error->getMessage());
            }
        }
    }

    public function testSourceChangesAfterPreflightPreserveOriginalAndRemoveTemporary(): void
    {
        $dir = sys_get_temp_dir() . '/upload-' . bin2hex(random_bytes(8));
        mkdir($dir);
        $target = $dir . '/target';
        file_put_contents($target, 'original');
        try {
            foreach (['ab', 'abcd'] as $data) {
                $upload = new class($data, 3, 0) extends UploadFile {
                    public function getStream(): Stream
                    {
                        return new class($this->getTempName()) extends Stream {
                            public function getSize(): ?int
                            {
                                return 3;
                            }
                        };
                    }
                };
                try {
                    $upload->moveTo($target);
                    $this->fail('Changed source accepted');
                } catch (FileException $error) {
                    $this->assertSame('original', file_get_contents($target));
                    $this->assertSame([], glob($dir . '/.upload-*'));
                }
            }
        } finally {
            unlink($target);
            rmdir($dir);
        }
    }

    public function testPartialUploadCannotOverwriteAnExistingFile(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'upload-source-');
        $target = $source . '-target';
        file_put_contents($source, 'partial');
        file_put_contents($target, 'original');

        try {
            $upload = new UploadFile($source, 7, UPLOAD_ERR_PARTIAL);
            $this->assertSame(UPLOAD_ERR_PARTIAL, $upload->getError());
            $this->expectException(FileException::class);
            $upload->moveTo($target);
        } finally {
            $contents = file_get_contents($target);
            unlink($source);
            unlink($target);
            $this->assertSame('original', $contents);
        }
    }

    public static function mismatchedSizes(): array
    {
        return [
            'short source' => [5, 10],
            'extra byte after a full chunk' => [1048577, 1048576],
        ];
    }

    #[DataProvider('mismatchedSizes')]
    public function testSizeMismatchKeepsOriginalAndRemovesTemporaryFile(int $actual, int $declared): void
    {
        $source = tempnam(sys_get_temp_dir(), 'upload-source-');
        $dir = $source . '-dir';
        mkdir($dir);
        $target = $dir . '/avatar';
        file_put_contents($source, str_repeat('x', $actual));
        file_put_contents($target, 'original');

        try {
            $upload = new UploadFile($source, $declared, UPLOAD_ERR_OK);
            $this->expectException(FileException::class);
            $upload->moveTo($target);
        } finally {
            $this->assertSame(0, $upload->getStream()->tell());
            $files = array_values(array_diff(scandir($dir), ['.', '..']));
            $contents = is_file($target) ? file_get_contents($target) : null;
            foreach ($files as $file) {
                unlink($dir . '/' . $file);
            }
            rmdir($dir);
            unlink($source);
            $this->assertSame(['avatar'], $files);
            $this->assertSame('original', $contents);
        }
    }

    public function testReplacingFilePreservesExistingPermissions(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'upload-source-');
        $target = $source . '-target';
        file_put_contents($source, 'new');
        file_put_contents($target, 'original');
        chmod($target, 0640);

        try {
            (new UploadFile($source, 3, UPLOAD_ERR_OK))->moveTo($target);
            clearstatcache(true, $target);
            $this->assertSame('new', file_get_contents($target));
            $this->assertSame(0640, fileperms($target) & 0777);
        } finally {
            unlink($source);
            unlink($target);
        }
    }

    public function testReplacingLinkedFileKeepsSymbolicLink(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'upload-source-');
        $target = $source . '-target';
        $link = $source . '-link';
        file_put_contents($source, 'new');
        file_put_contents($target, 'original');
        symlink($target, $link);

        try {
            (new UploadFile($source, 3, UPLOAD_ERR_OK))->moveTo($link);
            $this->assertTrue(is_link($link));
            $this->assertSame('new', file_get_contents($target));
        } finally {
            unlink($source);
            unlink($link);
            unlink($target);
        }
    }

    public function testMoveEmptyFile(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'upload-source-');
        $target = $source . '-target';

        try {
            $upload = new UploadFile(
                $source,
                0,
                UPLOAD_ERR_OK,
                'empty.txt',
                'text/plain'
            );

            $upload->moveTo($target);

            $this->assertFileExists($target);
            $this->assertSame(0, filesize($target));
        } finally {
            if (is_file($source)) {
                unlink($source);
            }
            if (is_file($target)) {
                unlink($target);
            }
        }
    }

    public function testMoveFilePreservesContents(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'upload-source-');
        $target = $source . '-target';
        file_put_contents($source, 'contents');

        try {
            $upload = new UploadFile($source, 8, UPLOAD_ERR_OK, 'file.txt', 'text/plain');
            $upload->moveTo($target);

            $this->assertSame('contents', file_get_contents($target));
            $this->assertSame(8, $upload->getSize());
            $this->assertSame(UPLOAD_ERR_OK, $upload->getError());
            $this->assertSame('file.txt', $upload->getClientFilename());
            $this->assertSame('text/plain', $upload->getClientMediaType());
        } finally {
            if (is_file($source)) {
                unlink($source);
            }
            if (is_file($target)) {
                unlink($target);
            }
        }
    }

    public function testMovePreservesFullChunksAndPartialTail(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'upload-source-');
        $target = $source . '-target';

        try {
            $size = file_put_contents($source, str_repeat('a', 1024 * 1024));
            $size += file_put_contents($source, str_repeat('b', 1024 * 1024), FILE_APPEND);
            foreach (['', "\0tail"] as $tail) {
                $size += file_put_contents($source, $tail, FILE_APPEND);
                (new UploadFile($source, $size, UPLOAD_ERR_OK))->moveTo($target);
                $this->assertSame(hash_file('sha256', $source), hash_file('sha256', $target));
            }
        } finally {
            unlink($source);
            if (is_file($target)) {
                unlink($target);
            }
        }
    }

    public function testMoveCopiesWholeFileAfterStreamWasPartiallyRead(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'upload-source-');
        $target = $source . '-target';
        file_put_contents($source, 'complete-contents');

        try {
            $upload = new UploadFile($source, 17, UPLOAD_ERR_OK);
            $this->assertSame('complete', $upload->getStream()->read(8));

            $upload->moveTo($target);

            $this->assertSame('complete-contents', file_get_contents($target));
        } finally {
            if (is_file($source)) {
                unlink($source);
            }
            if (is_file($target)) {
                unlink($target);
            }
        }
    }

    public function testMoveRejectsEmptyTargetPath(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'upload-source-');

        try {
            $upload = new UploadFile($source, 0, UPLOAD_ERR_OK);

            $this->expectException(FileException::class);
            $this->expectExceptionMessage('Please provide a valid path');
            $upload->moveTo('');
        } finally {
            if (is_file($source)) {
                unlink($source);
            }
        }
    }

    public function testMoveRejectsNegativeSize(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'upload-source-');

        try {
            $upload = new UploadFile($source, -1, UPLOAD_ERR_OK);

            $this->expectException(FileException::class);
            $this->expectExceptionMessage('Unable to retrieve stream');
            $upload->moveTo($source . '-target');
        } finally {
            if (is_file($source)) {
                unlink($source);
            }
        }
    }
}
