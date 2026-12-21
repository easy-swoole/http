<?php

namespace EasySwoole\Http\Message;

use EasySwoole\Http\Exception\FileException;
use Psr\Http\Message\UploadedFileInterface;

class UploadFile implements UploadedFileInterface
{
    private const COPY_CHUNK_SIZE = 1048576;

    private ?Stream $stream = null;
    private bool $moved = false;

    public function __construct(
        private string $tempName,
        private ?int $size,
        private int $errorStatus,
        private ?string $clientFilename = null,
        private ?string $clientMediaType = null
    ) {
        if ($size < 0) {
            throw new \InvalidArgumentException('Negative upload size');
        }
    }

    public function getTempName()
    {
        return $this->tempName;
    }

    public function getSize()
    {
        return $this->size;
    }

    public function getError()
    {
        return $this->errorStatus;
    }

    public function getClientFilename()
    {
        return $this->clientFilename;
    }

    public function getClientMediaType()
    {
        return $this->clientMediaType;
    }

    private function assertAvailable(): void
    {
        if ($this->moved) {
            throw new FileException('Upload already moved');
        }
        if ($this->errorStatus !== UPLOAD_ERR_OK) {
            throw new FileException('Upload failed', $this->errorStatus);
        }
    }

    public function getStream(): Stream
    {
        $this->assertAvailable();
        if ($this->stream === null) {
            $source = $this->tempName === '' ? false : fopen($this->tempName, 'rb');
            if ($source === false) {
                throw new FileException('Cannot open uploaded file');
            }
            $this->stream = new Stream($source);
        }
        return $this->stream;
    }

    private function validateTarget($targetPath): void
    {
        if (!is_string($targetPath) || $targetPath === '') {
            throw new \InvalidArgumentException('Expected a non-empty target path');
        }
        if (is_link($targetPath) || (file_exists($targetPath) && !is_file($targetPath))) {
            throw new FileException('Expected a regular file target');
        }
    }

    /**
     * Publish once in the destination directory. Swoole owns the original upload.
     * The caller supplies an existing directory and manages destination permissions.
     */
    public function moveTo($targetPath)
    {
        $this->assertAvailable();
        $this->validateTarget($targetPath);

        $temporary = dirname($targetPath) . DIRECTORY_SEPARATOR . '.upload-' . bin2hex(random_bytes(16));
        $target = fopen($temporary, 'xb');
        if ($target === false) {
            throw new FileException('Cannot create temporary file in target directory');
        }

        try {
            $stream = $this->getStream();
            $expected = $this->size ?? $stream->getSize();
            $stream->rewind();
            $this->copyStream($stream->getStreamResource(), $target, $expected);
            if (!fclose($target)) {
                throw new FileException('Cannot close temporary file');
            }
            if (!rename($temporary, $targetPath)) {
                throw new FileException('Cannot publish uploaded file');
            }
        } catch (\Throwable $error) {
            try {
                $this->discardTemporary($target, $temporary);
            } finally {
                // Keep the upload error primary even if cleanup throws.
                throw $error;
            }
        }

        $this->moved = true;
        $stream->close();
        $this->stream = null;
    }

    private function copyStream($source, $target, ?int $expected): void
    {
        while ($expected !== 0 && !feof($source)) {
            $limit = $expected === null
                ? self::COPY_CHUNK_SIZE
                : min(self::COPY_CHUNK_SIZE, $expected);

            $copied = stream_copy_to_stream($source, $target, $limit);
            if ($copied === false || ($copied === 0 && !feof($source))) {
                throw new FileException('Copy failed');
            }
            if ($expected !== null) {
                $expected -= $copied;
            }
        }

        if ($expected === null) {
            return;
        }
        if ($expected !== 0) {
            throw new FileException('Incomplete file');
        }
        if (!feof($source) && (fread($source, 1) !== '' || !feof($source))) {
            throw new FileException('Cannot confirm end of file');
        }
    }

    private function discardTemporary($target, string $path): void
    {
        try {
            if (is_resource($target)) {
                fclose($target);
            }
        } finally {
            unlink($path);
        }
    }
}
