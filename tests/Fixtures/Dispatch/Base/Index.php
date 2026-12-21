<?php

namespace EasySwoole\Http\Tests\Fixtures\Dispatch\Base;

use EasySwoole\Http\Tests\Fixtures\Dispatch\Base;

final class Index extends Base
{
    public function index(): void
    {
        $this->response()->write('base-index');
    }
}
