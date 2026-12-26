<?php

namespace EasySwoole\Http\Message;

use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\StreamInterface;

class Message implements MessageInterface
{
    private array $headers = [];
    private array $headerNames = [];

    public function __construct(
        ?array $headers = null,
        private ?StreamInterface $body = null,
        private $protocolVersion = '1.1'
    ) {
        foreach ($headers ?? [] as $name => $value) {
            $this->storeHeader((string) $name, $value, true);
        }
    }

    /** 清空消息数据，只解除对正文流的引用。 */
    protected function resetMessage(): void
    {
        $this->headers = [];
        $this->headerNames = [];
        $this->body = null;
        $this->protocolVersion = '1.1';
    }

    public function getProtocolVersion()
    {
        return $this->protocolVersion;
    }

    public function withProtocolVersion($version)
    {
        $this->protocolVersion = $version;
        return $this;
    }

    public function getHeaders()
    {
        return $this->headers;
    }

    public function hasHeader($name)
    {
        $lower = strtolower($name);
        return isset($this->headers[$this->headerNames[$lower] ?? $lower]);
    }

    public function getHeader($name)
    {
        $lower = strtolower($name);
        return $this->headers[$this->headerNames[$lower] ?? $lower] ?? [];
    }

    public function getHeaderLine($name)
    {
        return implode(', ', $this->getHeader($name));
    }

    public function withHeader($name, $value)
    {
        $this->storeHeader($name, $value, false);
        return $this;
    }

    public function withAddedHeader($name, $value)
    {
        $this->storeHeader($name, $value, true);
        return $this;
    }

    public function withoutHeader($name)
    {
        $lower = strtolower($name);
        unset($this->headers[$this->headerNames[$lower] ?? $lower], $this->headerNames[$lower]);
        return $this;
    }

    private function storeHeader(string $name, string|array $value, bool $append): void
    {
        $lower = strtolower($name);
        $key = $this->headerNames[$lower] ?? $lower;

        if (!isset($this->headers[$key])) {
            $key = $name;
            if ($name !== $lower) {
                $this->headerNames[$lower] = $name;
            }
        } elseif ($append) {
            foreach ((array) $value as $item) {
                $this->headers[$key][] = $item;
            }
            return;
        }

        $this->headers[$key] = is_array($value) ? array_values($value) : [$value];
    }

    public function getBody()
    {
        return $this->body ??= $this->createBody();
    }

    public function withBody(StreamInterface $body)
    {
        $this->body = $body;
        return $this;
    }

    protected function createBody(): StreamInterface
    {
        return new Stream();
    }

    protected function getInitializedBody(): ?StreamInterface
    {
        return $this->body;
    }
}
