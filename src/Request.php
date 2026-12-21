<?php

namespace EasySwoole\Http;

use EasySwoole\Http\Message\UploadFile;
use EasySwoole\Http\Message\Uri;
use Psr\Http\Message\StreamInterface;
use Swoole\Http\Request as SwooleRequest;

final class Request extends Message\ServerRequest
{
    private array $routeParams = [];

    public function __construct(private ?SwooleRequest $request = null)
    {
        if ($request === null) {
            parent::__construct();
            return;
        }

        $server = $request->server;
        $headers = $request->header ?? [];
        parent::__construct(
            $server['request_method'],
            $this->createUri($server, $headers),
            $headers,
            null,
            substr($server['server_protocol'], 5),
            $server
        );
        $this->withCookieParams($request->cookie ?? []);
        $this->withQueryParams($request->get ?? []);
        $this->withParsedBody($request->post ?? []);
    }

    public function getSwooleRequest()
    {
        return $this->request;
    }

    /** @internal */
    public function setRouteParams(array $params): void
    {
        $this->routeParams = $params;
    }

    public function getRouteParams(): array
    {
        return $this->routeParams;
    }

    public function getRouteParam(string $name, mixed $default = null): mixed
    {
        return $this->routeParams[$name] ?? $default;
    }

    public function withBody(StreamInterface $body)
    {
        $current = $this->getInitializedBody();
        if ($current !== null && $current !== $body) {
            throw new \LogicException('Request body already bound');
        }
        return parent::withBody($body);
    }

    protected function createBody(): StreamInterface
    {
        $content = $this->request?->getContent() ?? '';
        if ($content === false) {
            throw new \RuntimeException('Unable to read request body');
        }
        return new Message\StringStream($content);
    }

    protected function createUploadedFiles(): array
    {
        return $this->normalizeFiles($this->request?->files ?? []);
    }

    private function createUri(array $server, array $headers): Uri
    {
        $uri = new Uri();
        $uri->withPath($server['path_info'] ?? '')->withQuery($server['query_string'] ?? '');
        $host = $headers['host'] ?? '';
        if (is_array($host)) {
            $host = $host[array_key_first($host)] ?? '';
        }
        if ($host !== '') {
            [$host, $port] = $this->parseHost($host);
            if ($host !== '') {
                $uri->withScheme('http')->withHost($host)->withPort($port);
            }
        }
        return $uri;
    }

    private function parseHost(string $host): array
    {
        // Look for a port only after a bracketed IPv6 literal.
        if ($host[0] === '[') {
            $end = strpos($host, ']');
            if ($end === false || ($host[$end + 1] ?? '') !== ':') {
                return [$host, null];
            }
            $separator = $end + 1;
        } else {
            $separator = strpos($host, ':');
            if ($separator === false || $separator !== strrpos($host, ':')) {
                return [$host, null];
            }
        }
        $port = substr($host, $separator + 1);
        if (!preg_match('/^[0-9]+$/D', $port) || (int) $port > 65535) {
            $port = null;
        }
        return [substr($host, 0, $separator), $port === null ? null : (int) $port];
    }

    private function normalizeFiles(array $files): array
    {
        $uploads = [];
        foreach ($files as $name => $field) {
            $upload = $this->normalizeUpload($field, $this->hasFileColumns($field));
            if ($upload !== null) {
                $uploads[$name] = $upload;
            }
        }
        return $uploads;
    }

    private function hasFileColumns(array $field): bool
    {
        // 业务键也可能叫 tmp_name 和 error。沿相同的路径检查两列的叶子类型。
        $paths = $field['tmp_name'] ?? null;
        $errors = $field['error'] ?? null;
        if (!is_array($paths) || !is_array($errors)) {
            return false;
        }
        do {
            $key = array_key_first($paths);
            $paths = $paths[$key] ?? null;
            $errors = $errors[$key] ?? null;
        } while (is_array($paths) && is_array($errors));
        return is_string($paths) && is_int($errors);
    }

    private function normalizeUpload(array $node, bool $columns): UploadFile|array|null
    {
        if (is_int($node['error'] ?? null)) {
            return $this->createUploadFile($node);
        }

        $uploads = [];
        $children = $columns ? $node['tmp_name'] : $node;
        foreach ($children as $key => $child) {
            if ($columns) {
                // Transpose one branch at a time without copying the entire upload tree.
                $child = array_map(static fn (array $column) => $column[$key], $node);
            }
            $upload = $this->normalizeUpload($child, $columns);
            if ($upload !== null) {
                $uploads[$key] = $upload;
            }
        }
        return $uploads;
    }

    private function createUploadFile(array $file): ?UploadFile
    {
        $error = $file['error'];
        $path = $file['tmp_name'] ?? '';
        if ($error === UPLOAD_ERR_NO_FILE || ($error === UPLOAD_ERR_OK && $path === '')) {
            return null;
        }
        return new UploadFile($path, $file['size'] ?? null, $error, $file['name'] ?? null, $file['type'] ?? null);
    }
}
