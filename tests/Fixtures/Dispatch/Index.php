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

    public function router(): void
    {
        $this->response()->write('router-action');
    }

    public function hidden(): void
    {
        $this->response()->write('hidden-action');
    }

    public function orderReport(): void
    {
        $this->response()->write('unexpected fallback');
    }

    public function returnsPath(): string
    {
        return '/index/hello';
    }

    public function exception(): void
    {
        throw new \RuntimeException('controller error');
    }
}
