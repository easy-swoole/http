<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\Message\StringStream;
use PHPUnit\Framework\TestCase;

final class StringStreamTest extends TestCase
{
    public function testSeekAndReadBytesIncludingZero(): void
    {
        $stream = new StringStream("中\0A");
        $this->assertSame(5, $stream->getSize());
        $this->assertSame('', $stream->read(0));
        $this->assertSame('中', $stream->read(3));
        $stream->seek(-1, SEEK_END);
        $this->assertSame('A', $stream->getContents());
        $this->assertTrue($stream->eof());
        $stream->seek(-2, SEEK_CUR);
        $this->assertSame("\0A", $stream->read(100));
        $stream->rewind();
        $this->assertSame("中\0A", (string) $stream);
        $this->assertSame(5, $stream->tell());
        $this->assertSame("中\0A", (string) $stream);
        $this->assertSame([], $stream->getMetadata());
        $this->assertNull($stream->getMetadata('uri'));
    }

    public function testInvalidOperationsLeaveCursorAlone(): void
    {
        $stream = new StringStream('0');
        foreach ([
            fn () => $stream->write('x'), fn () => $stream->read(-1),
            fn () => $stream->seek(-1), fn () => $stream->seek(2),
            fn () => $stream->seek(1, SEEK_END), fn () => $stream->seek(0, 42),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected invalid operation');
            } catch (\RuntimeException) {
                $this->assertSame(0, $stream->tell());
            }
        }
        $this->assertSame('0', $stream->getContents());
    }

    public function testDetachReleasesContentWithoutReturningResource(): void
    {
        $stream = new StringStream('');
        $this->assertSame(0, $stream->getSize());
        $this->assertTrue($stream->eof());
        $this->assertNull($stream->detach());
        $stream->close();
        $this->assertSame('', (string) $stream);
        $this->assertNull($stream->getSize());
        $this->assertFalse($stream->isReadable());
        $this->assertFalse($stream->isSeekable());
        $this->expectException(\RuntimeException::class);
        $stream->tell();
    }
}
