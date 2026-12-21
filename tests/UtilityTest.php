<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\Message\Uri;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use EasySwoole\Http\Utility;
use PHPUnit\Framework\TestCase;

class UtilityTest extends TestCase
{
    public function testRequestCanBeSerialized(): void
    {
        $request = new Request();
        $request->withMethod('POST');
        $request->withUri(new Uri('http://example.com/path?a=1'));
        $request->withoutHeader('Host')->withHeader('host', 'example.com');
        $request->withHeader('Content-Type', 'text/plain');
        $request->withBody(new \EasySwoole\Http\Message\StringStream('payload'));

        $this->assertSame(
            "POST /path?a=1 HTTP/1.1\r\nhost: example.com\r\nContent-Type: text/plain\r\n\r\npayload",
            Utility::toString($request)
        );
    }

    public function testResponseCanBeSerialized(): void
    {
        $response = new Response();
        $response->withStatus(201);
        $response->withHeader('Content-Type', 'application/json');
        $response->write('{}');

        $this->assertSame(
            "HTTP/1.1 201 Created\r\nServer: EasySwoole\r\nContent-Type: application/json\r\n\r\n{}",
            Utility::toString($response)
        );
    }

    public function testHeaderItemCanBeSplitAndTrimmed(): void
    {
        $this->assertSame(['gzip', 'deflate', 'br'], Utility::headerItemToArray('gzip, deflate,br'));
    }

    public function testAuditDoesNotReconstructHostOrTouchBodyUnlessRequested(): void
    {
        $request = new Request();
        $request->withUri(new Uri('https://example.com/a?0#top'))->withoutHeader('host');
        $request->withHeader('X-List', ['a,b', '0', '']);
        $headers = "GET /a?0 HTTP/1.1\r\nX-List: a,b\r\nX-List: 0\r\nX-List: \r\n\r\n";
        $this->assertSame($headers, Utility::toString($request, withBody: false));
        $body = new \EasySwoole\Http\Message\StringStream('payload');
        $request->withBody($body);
        $body->read(3);
        $this->assertSame($headers, Utility::toString($request, false));
        $this->assertSame(3, $body->tell());
        $this->assertSame($headers . 'payload', Utility::toString($request));
        $this->assertTrue($body->eof());
    }

    public function testAuditExportsMessageNotTransfer(): void
    {
        $response = new Response();
        $response->sendFile(__FILE__);
        $this->assertSame("HTTP/1.1 200 OK\r\nServer: EasySwoole\r\n\r\n", Utility::toString($response));
        $response = new Response();
        $response->write('ABC');
        $response->withStatus(204);
        $this->assertStringEndsWith("\r\n\r\nABC", Utility::toString($response));
        $this->expectException(\InvalidArgumentException::class);
        Utility::toString(new \EasySwoole\Http\Message\Message());
    }
}
