<?php

namespace EasySwoole\Http\Tests\Fixtures\Dispatch;

use EasySwoole\Http\AbstractInterface\Controller;

final class Broken extends Controller
{
    public function __construct()
    {
        throw new \RuntimeException('constructor failed');
    }
}
