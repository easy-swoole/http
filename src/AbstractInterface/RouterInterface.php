<?php

namespace EasySwoole\Http\AbstractInterface;

use EasySwoole\Http\DispatcherConfig;
use FastRoute\RouteCollector;

interface RouterInterface
{
    /** Finish registration before returning. Do not re-enter the same dispatcher. */
    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void;
}
