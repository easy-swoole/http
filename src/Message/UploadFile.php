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
    private $tempName;
    private $stream;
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

    public function getStream()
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

        if ($this->size < 0) {
            throw new FileException('Unable to retrieve stream');
        }

        $dir = dirname($targetPath);
        if (!File::createDirectory($dir)) {
            throw new FileException(sprintf('Directory "%s" was not created', $dir));
        }

        $stream = $this->getStream();
        $stream->rewind();
        if (file_exists($targetPath) && realpath($this->tempName) === realpath($targetPath)) {
            return;
        }
        $target = fopen($targetPath, 'wb');
        if ($target === false) {
            throw new FileException(sprintf('Unable to open target file %s', $targetPath));
        }
        try {
            $copied = 0;
            while (!$stream->eof()) {
                $chunk = $stream->read(65536);
                if ($chunk === '') {
                    break;
                }
                if (fwrite($target, $chunk) !== strlen($chunk)) {
                    throw new FileException(sprintf('Unable to write target file %s', $targetPath));
                }
                $copied += strlen($chunk);
            }
            if ($copied !== $this->size) {
                throw new FileException(sprintf('Upload to %s interrupted', $targetPath));
            }
        } finally {
            fclose($target);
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
}
