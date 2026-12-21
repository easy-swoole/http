<?php

namespace EasySwoole\Http\Message;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class StringStream implements StreamInterface
{
    private int $offset = 0;
    private ?string $content;

    public function __construct(string $content)
    {
        $this->content = $content;
    }

    private function bytes(): string
    {
        return $this->content ?? throw new RuntimeException('Closed');
    }

    public function close(): void
    {
        $this->content = null;
    }

    public function detach(): mixed
    {
        $this->close();
        return null;
    }

    public function getSize(): ?int
    {
        return $this->content === null ? null : strlen($this->content);
    }

    public function isReadable(): bool
    {
        return $this->content !== null;
    }

    public function isSeekable(): bool
    {
        return $this->content !== null;
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Read-only');
    }

    public function tell(): int
    {
        $this->bytes();
        return $this->offset;
    }

    public function eof(): bool
    {
        return $this->content === null || $this->offset >= strlen($this->content);
    }

    public function getMetadata(?string $key = null): mixed
    {
        return $key === null ? [] : null;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $size = strlen($this->bytes());
        $base = match ($whence) {
            SEEK_SET => 0, SEEK_CUR => $this->offset, SEEK_END => $size,
            default => throw new RuntimeException('Invalid whence'),
        };
        if ($offset < -$base || $offset > $size - $base) {
            throw new RuntimeException('Invalid offset');
        }
        $this->offset = $base + $offset;
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function read(int $length): string
    {
        if ($length < 0) {
            throw new RuntimeException('Invalid length');
        }
        $part = substr($this->bytes(), $this->offset, $length);
        $this->offset += strlen($part);
        return $part;
    }

    public function getContents(): string
    {
        $bytes = $this->bytes();
        $part = $this->offset === 0 ? $bytes : substr($bytes, $this->offset);
        $this->offset = strlen($bytes);
        return $part;
    }

    public function __toString(): string
    {
        $bytes = $this->content ?? '';
        $this->offset = strlen($bytes);
        return $bytes;
    }
}
