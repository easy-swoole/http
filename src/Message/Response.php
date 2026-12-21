<?php

namespace EasySwoole\Http\Message;

use Psr\Http\Message\ResponseInterface;

class Response extends Message implements ResponseInterface
{
    private int $statusCode = 200;
    private string $reasonPhrase = 'OK';

    public function getStatusCode()
    {
        return $this->statusCode;
    }

    public function withStatus($code, $reasonPhrase = '')
    {
        $this->statusCode = $code;
        $this->reasonPhrase = $reasonPhrase === '' ? (Status::getReasonPhrase($this->statusCode) ?? '') : $reasonPhrase;
        return $this;
    }

    public function getReasonPhrase(): string
    {
        return $this->reasonPhrase;
    }
}
