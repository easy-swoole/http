<?php

namespace EasySwoole\Http;

use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class Utility
{
    public static function toString(MessageInterface $message, bool $withBody = true): string
    {
        $version = $message->getProtocolVersion();
        if ($message instanceof RequestInterface) {
            $text = sprintf("%s %s HTTP/%s\r\n", $message->getMethod(), $message->getRequestTarget(), $version);
        } elseif ($message instanceof ResponseInterface) {
            $text = sprintf("HTTP/%s %d %s\r\n", $version, $message->getStatusCode(), $message->getReasonPhrase());
        } else {
            throw new \InvalidArgumentException('Unsupported HTTP message');
        }

        foreach ($message->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $text .= "{$name}: {$value}\r\n";
            }
        }
        $text .= "\r\n";
        if ($withBody) {
            $text .= (string) $message->getBody();
        }
        return $text;
    }

    public static function headerItemToArray(string $header): array
    {
        return array_map('trim', explode(',', $header));
    }
}
