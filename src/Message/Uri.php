<?php

namespace EasySwoole\Http\Message;

use Psr\Http\Message\UriInterface;

class Uri implements UriInterface
{
    private string $scheme = '';
    private string $userInfo = '';
    private string $host = '';
    private ?int $port = null;
    private string $path = '';
    private string $query = '';
    private string $fragment = '';

    public function __construct($url = '')
    {
        if ($url === '') {
            return;
        }
        $parts = parse_url($url);
        if ($parts === false) {
            throw new \InvalidArgumentException('Invalid URI');
        }
        $this->scheme = strtolower($parts['scheme'] ?? '');
        $this->host = strtolower($parts['host'] ?? '');
        $this->userInfo = self::formatUserInfo($parts['user'] ?? '', $parts['pass'] ?? null);
        $this->port = $parts['port'] ?? null;
        $this->path = $parts['path'] ?? '';
        $this->query = $parts['query'] ?? '';
        $this->fragment = $parts['fragment'] ?? '';
    }

    public function getAuthority()
    {
        if ($this->host === '') {
            return '';
        }
        $prefix = $this->userInfo === '' ? '' : $this->userInfo . '@';
        return $prefix . $this->host . ($this->port === null ? '' : ':' . $this->port);
    }

    public function getScheme()
    {
        return $this->scheme;
    }

    public function withScheme($scheme)
    {
        $this->scheme = strtolower($scheme);
        return $this;
    }

    public function getUserInfo()
    {
        return $this->userInfo;
    }

    public function withUserInfo($user, $password = null)
    {
        $this->userInfo = self::formatUserInfo($user, $password);
        return $this;
    }

    private static function formatUserInfo(string $user, ?string $password): string
    {
        return $user === '' || $password === null ? $user : $user . ':' . $password;
    }

    public function getHost()
    {
        return $this->host;
    }

    public function withHost($host)
    {
        $this->host = strtolower($host);
        return $this;
    }

    public function getPort()
    {
        return $this->port;
    }

    public function withPort($port)
    {
        $this->port = $port;
        return $this;
    }

    public function getPath()
    {
        return $this->path;
    }

    public function withPath($path)
    {
        $this->path = $path;
        return $this;
    }

    public function getQuery()
    {
        return $this->query;
    }

    public function withQuery($query)
    {
        $this->query = $query;
        return $this;
    }

    public function getFragment()
    {
        return $this->fragment;
    }

    public function withFragment($fragment)
    {
        $this->fragment = $fragment;
        return $this;
    }

    public function __toString()
    {
        $uri = $this->scheme === '' ? '' : $this->scheme . ':';
        $authority = $this->getAuthority();
        $path = $this->path;
        if ($authority !== '') {
            $uri .= '//' . $authority;
        }
        if ($authority !== '' && $path !== '' && $path[0] !== '/') {
            $path = '/' . $path;
        } elseif ($authority === '' && str_starts_with($path, '//')) {
            $path = '/' . ltrim($path, '/');
        }
        return $uri . $path
            . ($this->query === '' ? '' : '?' . $this->query)
            . ($this->fragment === '' ? '' : '#' . $this->fragment);
    }
}
