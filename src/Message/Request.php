<?php

namespace EasySwoole\Http\Message;

use EasySwoole\Http\UrlParser;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

class Request extends Message implements RequestInterface
{
    private UriInterface $uri;
    private $requestTarget = null;

    public function __construct(
        private $method = 'GET',
        ?UriInterface $uri = null,
        ?array $headers = null,
        ?StreamInterface $body = null,
        $protocolVersion = '1.1'
    ) {
        parent::__construct($headers, $body, $protocolVersion);
        $this->uri = $uri ?? new Uri();
        if (!$this->hasHeader('Host')) {
            $this->syncHost($this->uri);
        }
    }

    public function getRequestTarget()
    {
        if ($this->requestTarget !== null && $this->requestTarget !== '') {
            return $this->requestTarget;
        }
        $path = $this->uri->getPath();
        if ($path === '*') {
            return '*';
        }
        $target = UrlParser::requestPath($path);
        $query = $this->uri->getQuery();
        return $query === null || $query === '' ? $target : $target . '?' . $query;
    }

    public function withRequestTarget($requestTarget)
    {
        $this->requestTarget = $requestTarget;
        return $this;
    }

    public function getMethod()
    {
        return $this->method;
    }

    public function withMethod($method)
    {
        $this->method = strtoupper($method);
        return $this;
    }

    public function getUri()
    {
        return $this->uri;
    }

    public function withUri(UriInterface $uri, $preserveHost = false)
    {
        $this->uri = $uri;
        if (!$preserveHost || ($this->getHeader('Host')[0] ?? '') === '') {
            $this->syncHost($uri);
        }
        return $this;
    }

    private function syncHost(UriInterface $uri): void
    {
        $host = $uri->getHost();
        if ($host === '') {
            return;
        }
        $port = $uri->getPort();
        $this->withHeader('Host', $port === null ? $host : $host . ':' . $port);
    }
}
