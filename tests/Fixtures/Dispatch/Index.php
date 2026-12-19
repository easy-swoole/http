<?php

namespace EasySwoole\Http\Tests\Fixtures\Dispatch;

use EasySwoole\Http\AbstractInterface\Controller;

class Index extends Controller
{
    public function index(): void
    {
        $this->response()->write('index');
    }

    public function hello(): void
    {
        $this->response()->write('hello');
    }

    public function forward(): string
    {
        return '/index/hello';
    }

    public function forwardToSelf(): string
    {
        return 'index/forwardToSelf.html';
    }

    public function loopA(): ?string
    {
        if ($this->request()->__getForwardCount() === ($this->request()->getQueryParam('stop') ?? 12)) {
            $this->response()->write('done');
            return null;
        }
        return '/index/loopB';
    }

    public function loopB(): string
    {
        return '/index/loopA';
    }

    public function exception(): void
    {
        throw new \RuntimeException('controller error');
    }
}
