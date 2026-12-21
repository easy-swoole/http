<?php

namespace EasySwoole\Http;

use EasySwoole\Http\Message\Uri;

class UrlParser
{
    /** @internal */
    public static function requestPath(?string $path): string
    {
        return ($path[0] ?? '') === '/' ? $path : '/' . $path;
    }

    public static function pathInfo($path)
    {
        $info = pathinfo($path);
        if (str_starts_with($info['basename'], '.')) {
            return $path;
        }

        $base = $info['dirname'] ?? '/';
        if ($info['filename'] === 'index') {
            return $base;
        }
        return rtrim($base, '/') . '/' . $info['filename'];
    }

    public static function appendQuery(string $url, array $args)
    {
        $uri = new Uri($url);
        parse_str($uri->getQuery(), $query);
        return (string) $uri->withQuery(http_build_query($args + $query, '', '&'));
    }
}
