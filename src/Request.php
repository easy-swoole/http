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
        return new Stream($this->request?->fd ? $this->request->rawContent() : '');
    }

    function getRequestParam(...$key)
    {
        $post = $this->getParsedBody() ?? [];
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

    private function initUri()
    {
        $uri = new Uri();
        $uri->withScheme("http");
        $uri->withPath($this->request->server['path_info']);
        $query = $this->request->server['query_string'] ?? '';
        $uri->withQuery($query);
        //host与port以header为准，防止经过proxy
        $host = $this->getHeader('host')[0] ?? null;
        if ($host !== null) {
            // IPv6 地址中的冒号不分隔端口，例如 [::1]:8080。
            $bracket = strrpos($host, ']');
            $separator = strpos($host, ':', $bracket === false ? 0 : $bracket + 1);
            $realHost = $separator === false ? $host : substr($host, 0, $separator);
            $port = $separator === false ? null : substr($host, $separator + 1);
        } else {
            $realHost = '127.0.0.1';
            $port = $this->request->server['server_port'];
        }
        $uri->withHost($realHost);
        $uri->withPort($port);
        return $uri;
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
        return new UploadFile(
            $file['tmp_name'],
            (int) $file['size'],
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
