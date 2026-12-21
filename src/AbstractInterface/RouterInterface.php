<?php

namespace EasySwoole\Http\AbstractInterface;

use EasySwoole\Http\DispatcherConfig;
use FastRoute\RouteCollector;

interface RouterInterface
{
    /** Register synchronously before the first route lookup. */
    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void;
}
