<?php

namespace EasySwoole\Http\Tests\Fixtures\Dispatch;

use EasySwoole\Http\AbstractInterface\REST;

class Product extends REST
{
    public function GETDetail(): void
    {
        $this->response()->write('product');
    }

    public function GET0(): void
    {
        $this->response()->write('zero');
    }
}
