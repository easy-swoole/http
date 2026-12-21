<?php

namespace EasySwoole\Http\Tests\Fixtures\Dispatch;

use EasySwoole\Http\AbstractInterface\Controller;

final class Hidden extends Controller
{
    private function __construct()
    {
    }
}
