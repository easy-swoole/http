<?php

namespace EasySwoole\Http\Message;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

class ServerRequest extends Request implements ServerRequestInterface
{
    private array $cookies = [];
    private array $query = [];
    private array $attributes = [];
    private mixed $parsedBody = [];
    private ?array $uploadedFiles = null;

    public function __construct(
        $method = 'GET',
        ?UriInterface $uri = null,
        ?array $headers = null,
        ?StreamInterface $body = null,
        $protocolVersion = '1.1',
        private $serverParams = []
    ) {
        parent::__construct($method, $uri, $headers, $body, $protocolVersion);
    }

    public function getServerParams()
    {
        return $this->serverParams;
    }

    public function getCookieParams($name = null)
    {
        return $name === null ? $this->cookies : ($this->cookies[$name] ?? null);
    }

    public function withCookieParams(array $cookies)
    {
        $this->cookies = $cookies;
        return $this;
    }

    public function addCookieParams(array $cookies)
    {
        $this->cookies = $cookies + $this->cookies;
        return $this;
    }

    public function getQueryParams()
    {
        return $this->query;
    }

    public function getQueryParam($name)
    {
        return $this->query[$name] ?? null;
    }

    public function withQueryParams(array $query)
    {
        $this->query = $query;
        return $this;
    }

    public function addQueryParams(array $query)
    {
        $this->query = $query + $this->query;
        return $this;
    }

    public function getRequestParam(...$key)
    {
        $post = $this->parsedBody ?? [];
        if (!$key) {
            return $post + $this->query;
        }
        $single = count($key) === 1;
        $result = [];
        foreach ($key as $name) {
            $value = array_key_exists($name, $post) ? $post[$name] : ($this->query[$name] ?? null);
            if ($single) {
                return $value;
            }
            $result[$name] = $value;
        }
        return $result;
    }

    public function getParsedBody($name = null)
    {
        return $name === null ? $this->parsedBody : ($this->parsedBody[$name] ?? null);
    }

    public function withParsedBody($data)
    {
        $this->parsedBody = $data;
        return $this;
    }

    public function addParsedBody(array $data)
    {
        $this->parsedBody = $data + ($this->parsedBody ?? []);
        return $this;
    }

    public function getAttributes()
    {
        return $this->attributes;
    }

    public function getAttribute($name, $default = null)
    {
        return array_key_exists($name, $this->attributes) ? $this->attributes[$name] : $default;
    }

    public function withAttribute($name, $value)
    {
        $this->attributes[$name] = $value;
        return $this;
    }

    public function addAttributes(array $attributes)
    {
        $this->attributes = $attributes + $this->attributes;
        return $this;
    }

    public function withoutAttribute($name)
    {
        unset($this->attributes[$name]);
        return $this;
    }

    public function getUploadedFiles()
    {
        return $this->uploadedFiles ??= $this->createUploadedFiles();
    }

    public function getUploadedFile($name)
    {
        return $this->getUploadedFiles()[$name] ?? null;
    }

    public function withUploadedFiles(array $uploadedFiles)
    {
        $this->uploadedFiles = $uploadedFiles;
        return $this;
    }

    protected function createUploadedFiles(): array
    {
        return [];
    }
}
