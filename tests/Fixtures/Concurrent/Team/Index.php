<?php

namespace EasySwoole\Http\Tests\Fixtures\Concurrent\Team;

use EasySwoole\Http\AbstractInterface\Controller;

final class Index extends Controller
{
    public function show(): void
    {
        $this->response()->write('team');
    }
}
