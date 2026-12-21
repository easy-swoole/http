<?php

namespace EasySwoole\Http\Tests\Fixtures\Dispatch;

use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\DispatcherConfig;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use FastRoute\RouteCollector;

final class Router implements RouterInterface
{
    public static int $registrations = 0;

    public static function initialize(RouteCollector $routes, DispatcherConfig $config): void
    {
        self::$registrations++;
        $routes->get('/', '/index/hello');
        $routes->get('/.well-known', '/index');
        $routes->addRoute('MiXeD', '/custom', static function (Request $request, Response $response): void {
            $response->write($request->getMethod());
        });
        $routes->get('/orders/{id:\d+}', static function (Request $request): string {
            $request->withAttribute('seen', $request->getRouteParam('id'));
            return '/orderReport/detail';
        });
        $routes->get('/download/{name}', '/orderReport/detail');
        $routes->get('/download', '/index/hello');
        $routes->get('/stop', static function (Request $request, Response $response) {
            $response->write('stop');
            return $request->getAttribute('return');
        });
        $routes->get('/alias', 'index/hello.html');
        $routes->get('/base-alias', '/base');
        $routes->get('/router-alias', static fn () => '/router');
        $routes->get('/blank', '');
        $routes->get('/zero', '0');
        $routes->get('/function', 'time');
        $routes->get('/double', '/a/b.v1.html');
        $routes->addRoute(['POST', 'PUT'], '/index/hello', '/index/hello');
        $routes->get('/resource', '/product/detail');
        $routes->head('/explicit', static function (Request $request, Response $response): void {
            $response->withHeader('X-Method', $request->getMethod());
        });
        $routes->get('/explicit', '/index/hello');
    }
}
