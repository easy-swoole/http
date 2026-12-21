<?php

namespace EasySwoole\Http\Tests\Fixtures\Dispatch;

use EasySwoole\Http\AbstractInterface\Controller;

class OrderReport extends Controller
{
    public function detail(): void
    {
        $request = $this->request();
        $this->response()->write($request->getRouteParam('id') ?? $request->getRouteParam('name', 'default'));
    }
}
