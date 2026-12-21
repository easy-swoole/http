<?php

namespace EasySwoole\Http\Tests\Fixtures\Init;

use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\DispatcherConfig;
use FastRoute\RouteCollector;

class Router implements RouterInterface
{
    public static int $attempts = 0;

    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void
    {
        if (++self::$attempts === 1) {
            throw new \RuntimeException('initialization');
        }
        $config->setPathInfoMode(true)->setGlobalMode(true)->setRouterNotFoundCallBack(null);
        $routes->get('/ready', static fn ($request, $response) => $response->write('ready'));
        $routes->addRoute('OPTIONS', '*', static fn ($request, $response) => $response->withStatus(204));
    }
}
