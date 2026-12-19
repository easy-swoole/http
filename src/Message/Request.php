<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/5/24
 * Time: 下午3:19
 */

namespace EasySwoole\Http\Message;


use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

class Request extends Message implements RequestInterface
{
    private $uri;
    private $method;
    private $target;

    function __construct($method = 'GET', Uri|null $uri = null, array|null $headers = null, Stream|null $body = null, $protocolVersion = '1.1')
    {
        $this->method = $method;
        if ($uri != null) {
            $this->uri = $uri;
        }else{
            $this->uri = new Uri();
        }
        parent::__construct($headers, $body, $protocolVersion);
    }

    public function getRequestTarget()
    {
        if (!empty($this->target)) {
            return $this->target;
        }
        if ($this->uri instanceof Uri) {
            $target = $this->uri->getPath();
            if ($target == '') {
                $target = '/';
            }
            if ($this->uri->getQuery() != '') {
                $target .= '?' . $this->uri->getQuery();
            }
        } else {
            $target = "/";
        }
        return $target;
    }

    public function withRequestTarget($requestTarget)
    {
        $this->target = $requestTarget;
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
        if($this->uri == null){
            $this->uri = new Uri();
        }
        return $this->uri;
    }

    public function withUri(UriInterface $uri, $preserveHost = false)
    {
        $this->uri = $uri;
        $host = $uri->getHost();
        if ($host === null || $host === '') {
            return $this;
        }

        $header = 'Host';
        foreach ($this->getHeaders() as $name => $values) {
            if (strcasecmp($name, 'Host') === 0) {
                if ($preserveHost && ($values[0] ?? '') !== '') {
                    return $this;
                }
                $header = $name;
                break;
            }
        }
        $port = $uri->getPort();
        if ($port !== null) {
            $host .= ':' . $port;
        }
        $this->withHeader($header, $host);
        return $this;
    }
}
