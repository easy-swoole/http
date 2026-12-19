<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/5/24
 * Time: 下午3:40
 */

namespace EasySwoole\Http;


use EasySwoole\Http\Message\ServerRequest;
use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\Message\UploadFile;
use EasySwoole\Http\Message\Uri;

class Request extends ServerRequest
{
    private \Swoole\Http\Request|null $request = null;
    private int $__forward_count = 0;

    function __construct(\Swoole\Http\Request|null $request = null)
    {
        if($request){
            $this->request = $request;
            $this->initHeaders();
            $protocol = str_replace('HTTP/', '', $request->server['server_protocol']) ;
            $uri = $this->initUri();
            $files = $this->initFiles();
            $method = $request->server['request_method'];
            parent::__construct($method, $uri, null, null, $protocol, $request->server);
            $this->withCookieParams($this->initCookie())->withQueryParams($this->initGet())->withParsedBody($this->initPost())->withUploadedFiles($files);
        }
    }

    protected function createBody(): Stream
    {
        $content = $this->request?->fd ? $this->request->rawContent() : '';
        if ($content === false) {
            throw new \InvalidArgumentException('Unable to read the Swoole request body');
        }
        return new Stream($content);
    }

    function getRequestParam(...$key)
    {
        $post = $this->getParsedBody() ?? [];
        if (is_object($post)) {
            $post = get_object_vars($post);
        }
        $get = $this->getQueryParams();
        if (!$key) {
            return $post + $get;
        }

        $single = count($key) === 1;
        $result = [];
        foreach ($key as $name) {
            // POST 显式传 null 时仍然优先于同名的 GET 参数。
            $value = array_key_exists($name, $post) ? $post[$name] : ($get[$name] ?? null);
            if ($single) {
                return $value;
            }
            $result[$name] = $value;
        }
        return $result;
    }

    function getSwooleRequest()
    {
        return $this->request;
    }

    /** @internal */
    public function __getForwardCount(): int
    {
        return $this->__forward_count;
    }

    /** @internal */
    public function __forward(string $path): void
    {
        $this->getUri()->withPath($path);
        ++$this->__forward_count;
    }

    private function initUri()
    {
        $uri = new Uri();
        $uri->withScheme("http");
        $uri->withPath($this->request->server['path_info']);
        $query = $this->request->server['query_string'] ?? '';
        $uri->withQuery($query);
        //host与port以header为准，防止经过proxy
        $host = $this->getHeader('host')[0] ?? null;
        if ($host === null || $host === '') {
            $realHost = '127.0.0.1';
            $port = $this->request->server['server_port'] ?? null;
        } else {
            [$realHost, $port] = $this->parseHost($host);
        }
        $uri->withHost($realHost);
        $uri->withPort($port);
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
        return [substr($host, 0, $separator), $port];
    }

    private function initHeaders(): void
    {
        $headers = $this->request->header ?? [];
        foreach ($headers as $header => $val){
            $this->withAddedHeader(strtolower($header),$val);
        }
    }

    private function initFiles(): array
    {
        if(isset($this->request->files)){
            $normalized = array();
            foreach($this->request->files as $key => $value){
                if(is_array($value) && array_key_exists('tmp_name', $value)){
                    $file = $this->initFile($value);
                    if($file){
                        $normalized[$key] = $file;
                    }
                //如果是二维数组文件
                }else if(is_array($value)){
                    $normalized[$key] = [];
                    foreach($value as $file){
                        if (!is_array($file) || empty($file['tmp_name'])){
                            continue;
                        }
                        $file = $this->initFile($file);
                        if($file){
                            $normalized[$key][] = $file;
                        }
                    }
                }
            }
            return $normalized;
        }else{
            return [];
        }
    }

    private function initFile(array $file)
    {
        if(empty($file['tmp_name'])){
            return null;
        }
        $size = $file['size'] ?? null;
        if (is_string($size) && (string) (int) $size === $size) {
            $size = (int) $size;
        }
        return new UploadFile(
            $file['tmp_name'],
            $size,
            (int) $file['error'],
            $file['name'],
            $file['type']
        );
    }

    private function initCookie()
    {
        return $this->request->cookie ?? [];
    }

    private function initPost()
    {
        return $this->request->post ?? [];
    }

    private function initGet()
    {
        return $this->request->get ?? [];
    }

    final public function __toString():string
    {
        return Utility::toString($this);
    }

    public function __destruct()
    {
        $this->closeBody();
        $this->request = null;
    }

}
