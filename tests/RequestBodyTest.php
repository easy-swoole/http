<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\Request;
use PHPUnit\Framework\TestCase;

class RequestBodyTest extends TestCase
{
    private function source()
    {
        $source = $this->createMock(\Swoole\Http\Request::class);
        $source->fd = 1;
        $source->server = [
            'server_protocol' => 'HTTP/1.1',
            'path_info' => '/',
            'request_method' => 'POST',
            'server_port' => 80,
        ];
        return $source;
    }

    public function testFirstBodyAccessLoadsAndCachesStream()
    {
        $source = $this->source();
        $reads = 0;
        $source->expects($this->once())->method('rawContent')->willReturnCallback(function () use (&$reads) {
            ++$reads;
            return 'payload';
        });
        $request = new Request($source);
        $this->assertSame(0, $reads);
        $body = $request->getBody();
        $this->assertSame('payload', (string) $body);
        $this->assertSame($body, $request->getBody());
    }

    public function testUnusedAndReplacedBodiesSkipRawContent()
    {
        $source = $this->source();
        $source->expects($this->never())->method('rawContent');
        $request = new Request($source);
        $request->getUploadedFiles();
        unset($request);

        $request = new Request($source);
        $replacement = new Stream('replacement');
        $request->withBody($replacement);
        $this->assertSame($replacement, $request->getBody());
        unset($request);
    }
}
