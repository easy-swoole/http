<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\Message\Request;
use EasySwoole\Http\Message\Uri;
use EasySwoole\Http\Utility;
use PHPUnit\Framework\TestCase;

class RequestMessageTest extends TestCase
{
    public function testRequestTargetContainsPathAndQuery(): void
    {
        $request = new Request('GET', new Uri('/items?page=2'));

        $this->assertSame('/items?page=2', $request->getRequestTarget());
    }

    public function testExplicitRequestTargetTakesPrecedence(): void
    {
        $request = new Request('GET', new Uri('/items'));
        $request->withRequestTarget('*');

        $this->assertSame('*', $request->getRequestTarget());
    }

    public function testConstructorSetterAndRequestLinePreserveMethodCase(): void
    {
        foreach (['POST', 'post', 'MiXeD'] as $method) {
            $this->assertSame($method, (new Request($method))->getMethod());
            $request = new Request();
            $this->assertSame($request, $request->withMethod($method));
            $this->assertSame($method, $request->getMethod());
            $this->assertSame("$method / HTTP/1.1\r\n\r\n", Utility::toString($request, false));
        }
    }

    public function testChangingUriUpdatesHostHeader(): void
    {
        $request = new Request();
        $request->withUri(new Uri('https://example.com:8443/path'));

        $this->assertSame(['example.com:8443'], $request->getHeader('Host'));
    }

    public function testChangingUriCanPreserveHostHeader(): void
    {
        $request = new Request();
        $request->withHeader('Host', 'original.example');
        $request->withUri(new Uri('https://new.example/path'), true);

        $this->assertSame(['original.example'], $request->getHeader('Host'));
    }

    public function testChangingUriReplacesExistingHostWithoutChangingHeaderName(): void
    {
        foreach (['host', 'Host', 'HOST'] as $name) {
            $request = new Request();
            $request->withHeader($name, 'old.example');
            $request->withUri(new Uri('https://[::1]:8443/path'));

            $this->assertSame([$name => ['[::1]:8443']], $request->getHeaders());
        }
    }

    public function testPreserveHostFillsMissingOrEmptyHost(): void
    {
        $request = new Request();
        $request->withUri(new Uri('https://first.example'), true);
        $this->assertSame(['first.example'], $request->getHeader('Host'));
        $request->withHeader('Host', '');
        $request->withUri(new Uri('https://second.example'), true);
        $this->assertSame(['second.example'], $request->getHeader('Host'));
    }

    public function testChangingCurrentUriInPlaceRefreshesHost(): void
    {
        $request = new Request('GET', new Uri('https://old.example'));
        $request->withHeader('host', 'old.example');
        $request->withUri($request->getUri()->withHost('new.example'));

        $this->assertSame(['new.example'], $request->getHeader('host'));
    }

    public function testThirdPartyInterfacesAndExplicitHostArePreserved(): void
    {
        $uri = $this->createStub(\Psr\Http\Message\UriInterface::class);
        $uri->method('getHost')->willReturn('example.com');
        $uri->method('getPort')->willReturn(8443);
        $uri->method('getPath')->willReturn('0');
        $uri->method('getQuery')->willReturn('0');
        $stream = $this->createStub(\Psr\Http\Message\StreamInterface::class);
        $request = new \EasySwoole\Http\Message\ServerRequest(uri: $uri, body: $stream);
        $this->assertSame($uri, $request->getUri());
        $this->assertSame($stream, $request->getBody());
        $this->assertSame('/0?0', $request->getRequestTarget());
        $this->assertSame('example.com:8443', $request->getHeaderLine('host'));
        $explicit = new Request(uri: $uri, headers: ['host' => '0']);
        $explicit->withUri($uri, true);
        $this->assertSame(['host' => ['0']], $explicit->getHeaders());
        $this->assertSame('0', $explicit->withRequestTarget('0')->getRequestTarget());
        $this->assertSame('/0?0', $explicit->withRequestTarget('')->getRequestTarget());
    }
}
