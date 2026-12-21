<?php

namespace EasySwoole\Http\Tests\Fixtures\Concurrent;

use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\DispatcherConfig;
use FastRoute\RouteCollector;
use Swoole\Coroutine\Channel;

final class Router implements RouterInterface
{
    public static int $registrations = 0;
    public static ?Channel $gate = null;

    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void
    {
        self::$registrations++;
        $routes->get('/ready', '/team/show');
        if (self::$gate !== null && self::$gate->pop(2) !== 'success') {
            throw new \RuntimeException('Registration failed');
        }
        $config->setPathInfoMode(true);
    }
}
