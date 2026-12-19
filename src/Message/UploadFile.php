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
        if (!(is_string($targetPath) && false === empty($targetPath))) {
            throw new FileException('Please provide a valid path');
        }

        if ($this->error !== UPLOAD_ERR_OK && $this->error !== '0') {
            throw new FileException(sprintf('File upload failed with error %s', $this->error));
        }

        if ($this->size < 0) {
            throw new FileException('Unable to retrieve stream');
        }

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

        $stream = $this->getStream();
        $stream->rewind();

        $mode = null;
        if (file_exists($targetPath)) {
            $mode = fileperms($targetPath);
            if (!is_file($targetPath) || !is_writable($targetPath) || $mode === false) {
                throw new FileException(sprintf('Unable to replace target file %s', $targetPath));
            }
        }

        // 同目录独占创建，沿用新文件的默认权限。复制完整后再替换目标。
        $temporary = $dir . '/.upload-' . bin2hex(random_bytes(12));
        $targetStream = fopen($temporary, 'xb');
        if ($targetStream === false) {
            throw new FileException(sprintf('Unable to open target file %s', $targetPath));
        }

        try {
            if ($mode !== null && !chmod($temporary, $mode & 0777)) {
                throw new FileException(sprintf('Unable to preserve permissions for %s', $targetPath));
            }
            // 限制单次复制长度，降低并发复制大文件时的进程内存峰值。
            $source = $stream->getStreamResource();
            $movedSize = 0;
            do {
                $copied = stream_copy_to_stream($source, $targetStream, self::COPY_CHUNK_SIZE);
                if ($copied === false) {
                    throw new FileException(sprintf('File upload specified path(%s) interrupted', $targetPath));
                }
                $movedSize += $copied;
            } while ($copied > 0);

            if (!fclose($targetStream) || $movedSize !== $this->size) {
                throw new FileException(sprintf('File upload specified path(%s) interrupted', $targetPath));
            }
            if (!rename($temporary, $targetPath)) {
                throw new FileException(sprintf('Unable to replace target file %s', $targetPath));
            }
        } catch (\Throwable $throwable) {
            if (is_resource($targetStream)) {
                fclose($targetStream);
            }
            unlink($temporary);
            throw $throwable;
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
