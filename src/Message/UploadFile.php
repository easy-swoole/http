<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/5/24
 * Time: 下午3:20
 */

namespace EasySwoole\Http\Message;


use EasySwoole\Http\Exception\FileException;
use EasySwoole\Utility\File;
use Psr\Http\Message\UploadedFileInterface;

class UploadFile implements UploadedFileInterface
{
    private const COPY_CHUNK_SIZE = 1024 * 1024;

    private $tempName;
    private Stream|null $stream = null;
    private $size;
    private $error;
    private $clientFileName;
    private $clientMediaType;

    function __construct( $tempName,$size, $errorStatus, $clientFilename = null, $clientMediaType = null)
    {
        $this->tempName = $tempName;
        $this->error = $errorStatus;
        $this->size = $size;
        $this->clientFileName = $clientFilename;
        $this->clientMediaType = $clientMediaType;
    }

    public function getTempName()
    {
        return $this->tempName;
    }

    public function getStream():Stream
    {
        if ($this->stream === null) {
            $resource = fopen($this->tempName, 'rb');
            if ($resource === false) {
                throw new FileException('Unable to open uploaded file stream');
            }
            $this->stream = new Stream($resource);
        }
        return $this->stream;
    }

    public function moveTo($targetPath)
    {
        if (!is_string($targetPath) || empty($targetPath)) {
            throw new FileException('Please provide a valid path');
        }

        if ($this->error !== UPLOAD_ERR_OK && $this->error !== '0') {
            throw new FileException(sprintf('File upload failed with error %s', $this->error));
        }

        $declared = $this->declaredSize();
        $stream = $this->getStream();
        $actual = $stream->getSize();
        $expected = $declared ?? $actual;
        if ($expected === null || ($actual !== null && $actual !== $expected)) {
            throw new FileException(sprintf('File upload specified path(%s) interrupted', $targetPath));
        }
        $stream->rewind();

        [$targetPath, $mode] = $this->prepareTarget($targetPath);
        // 同目录独占创建，沿用新文件的默认权限。复制完整后再替换目标。
        $temporary = dirname($targetPath) . '/.upload-' . bin2hex(random_bytes(12));
        $targetStream = fopen($temporary, 'xb');
        if ($targetStream === false) {
            throw new FileException(sprintf('Unable to open target file %s', $targetPath));
        }

        try {
            if ($mode !== null && !chmod($temporary, $mode & 0777)) {
                throw new FileException(sprintf('Unable to preserve permissions for %s', $targetPath));
            }
            $this->copyExactly($stream->getStreamResource(), $targetStream, $expected);
            if (!fclose($targetStream)) {
                throw new FileException(sprintf('File upload specified path(%s) interrupted', $targetPath));
            }
            if (!rename($temporary, $targetPath)) {
                throw new FileException(sprintf('Unable to replace target file %s', $targetPath));
            }
        } catch (\Throwable $throwable) {
            $this->discardTemporary($targetStream, $temporary);
            throw $throwable;
        }
    }

    private function declaredSize(): ?int
    {
        $size = $this->size;
        if ($size === null || (is_int($size) && $size >= 0)) {
            return $size;
        }
        if (is_string($size) && preg_match('/^[0-9]+$/D', $size)) {
            $digits = ltrim($size, '0');
            if ($digits === '' || (string) (int) $digits === $digits) {
                return (int) $digits;
            }
        }
        throw new FileException('Unable to retrieve stream');
    }

    private function prepareTarget(string $targetPath): array
    {
        // 保留原来写入符号链接所指文件的行为，避免 rename 直接替换链接。
        if (is_link($targetPath)) {
            $resolved = realpath($targetPath);
            if ($resolved === false) {
                throw new FileException(sprintf('Unable to resolve target file %s', $targetPath));
            }
            $targetPath = $resolved;
        }

        $dir = dirname($targetPath);
        if (!File::createDirectory($dir)) {
            throw new FileException(sprintf('Directory "%s" was not created', $dir));
        }
        $mode = null;
        if (file_exists($targetPath)) {
            $mode = fileperms($targetPath);
            if (!is_file($targetPath) || !is_writable($targetPath) || $mode === false) {
                throw new FileException(sprintf('Unable to replace target file %s', $targetPath));
            }
        }
        return [$targetPath, $mode];
    }

    private function copyExactly($source, $target, int $remaining): void
    {
        while ($remaining > 0) {
            $copied = stream_copy_to_stream($source, $target, min(self::COPY_CHUNK_SIZE, $remaining));
            if ($copied === false || $copied === 0) {
                throw new FileException('Upload interrupted during copy');
            }
            $remaining -= $copied;
        }
        // Detect growth since fstat, including a formerly empty source.
        if (fread($source, 1) !== '' || !feof($source)) {
            throw new FileException('Upload size changed during copy');
        }
    }

    private function discardTemporary($stream, string $path): void
    {
        // Warning-to-exception handlers must not mask the original failure.
        try {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        } catch (\Throwable $ignored) {
            // Still attempt removal even if close failed.
        }
        try {
            @unlink($path);
        } catch (\Throwable $ignored) {
            // The caller rethrows the original exception.
        }
    }

    public function getSize()
    {
        return $this->size;
    }

    public function getError()
    {
        return $this->error;
    }

    public function getClientFilename()
    {
        return $this->clientFileName;
    }

    public function getClientMediaType()
    {
        return $this->clientMediaType;
    }

    public function __destruct()
    {
        $this->stream?->close();
    }
}
