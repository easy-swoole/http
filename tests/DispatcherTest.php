<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\ActionCache;
use EasySwoole\Http\Dispatcher;
use EasySwoole\Http\DispatcherConfig;
use EasySwoole\Http\Exception\RouterError;
use EasySwoole\Http\ReflectionCache;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use EasySwoole\Http\Tests\Fixtures\Dispatch\OrderReport;
use EasySwoole\Http\Tests\Fixtures\Dispatch\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DispatcherTest extends TestCase
{
    private const PREFIX = __NAMESPACE__ . '\\Fixtures\\Dispatch';
    private const DIR = __DIR__ . '/Fixtures/Dispatch';

    private function runRequest(Dispatcher $dispatcher, string $path, string $method = 'GET'): Response
    {
        $request = (new Request())->withMethod($method);
        $request->getUri()->withPath($path);
        $response = new Response();
        $dispatcher->dispatch($request, $response);
        $this->assertSame($path, $request->getUri()->getPath());
        $this->assertSame(Response::STATUS_NOT_END, $response->isEndResponse());
        return $response;
    }

    public function testRouteParametersArePerRequestAndCachesUseClassNames(): void
    {
        $dispatcher = new Dispatcher();
        $dispatcher->getConfig()->setNamespacePrefix('\\' . self::PREFIX . '\\')->setControllerDir(self::DIR);
        $this->assertSame(self::DIR, $dispatcher->getConfig()->getControllerDir());
        $initial = Router::$registrations;
        $this->assertSame(self::PREFIX, $dispatcher->getConfig()->getNamespacePrefix());
        $this->assertSame('hello', (string) $this->runRequest($dispatcher, '')->getBody());
        $snapshot = static fn () => [
            (new \ReflectionClass(ReflectionCache::class))->getStaticProperties()['classes'],
            (new \ReflectionClass(ActionCache::class))->getStaticProperties()['cache'],
        ];
        foreach (['0', '1', '999999'] as $id) {
            $request = (new Request())->withQueryParams(['id' => '9'])->withParsedBody(['id' => '200']);
            $request->getUri()->withPath('/orders/' . $id);
            $response = new Response();
            $dispatcher->dispatch($request, $response);
            $this->assertSame($id, (string) $response->getBody());
            $this->assertSame(['id' => $id], $request->getRouteParams());
            $this->assertSame($id, $request->getAttribute('seen'));
            $this->assertNull($request->getAttribute('id'));
            $this->assertSame('200', $request->getRequestParam('id'));
            $this->assertSame('9', $request->getQueryParam('id'));
            $this->assertSame('/orders/' . $id, $request->getUri()->getPath());
            $warm ??= $snapshot();
            $this->assertSame($warm, $snapshot());
        }
        $this->assertArrayHasKey(OrderReport::class, $warm[0]);
        $this->assertSame(['detail' => true], $warm[1][OrderReport::class]);
        $this->assertSame('default', (string) $this->runRequest($dispatcher, '/ORDERREPORT/detail')->getBody());
        $this->assertSame(404, $this->runRequest($dispatcher, '/orderReport/notThere')->getStatusCode());
        $this->assertSame(404, $this->runRequest($dispatcher, '/noClass/notThere')->getStatusCode());
        $this->assertSame($warm, $snapshot());
        $this->assertSame($initial + 1, Router::$registrations);
    }

    public function testPathModeControlsOnlyMatchingAndPreservesOriginalUri(): void
    {
        foreach ([true, false] as $mode) {
            $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX, pathInfoMode: $mode, controllerDir: self::DIR));
            $expected = $mode ? 'report.v1' : 'report.v1.pdf';
            $this->assertSame($expected, (string) $this->runRequest($dispatcher, '/download/report.v1.pdf')->getBody());
            $this->assertSame($mode ? 'hello' : 'index', (string) $this->runRequest($dispatcher, '/download/index')->getBody());
            $this->assertSame('hello', (string) $this->runRequest($dispatcher, '/alias')->getBody());
            $this->assertSame('zero', (string) $this->runRequest($dispatcher, '/product/0')->getBody());
            foreach (['html', 'php'] as $suffix) {
                $this->assertSame('default', (string) $this->runRequest($dispatcher, "/orderReport/detail.$suffix")->getBody());
            }
            $this->assertSame('', (string) $this->runRequest($dispatcher, '/index/returnsPath')->getBody());
        }
    }

    public function testDotSegmentsSurviveMatchingAndControllerFallback(): void
    {
        foreach ([true, false] as $mode) {
            $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX, pathInfoMode: $mode, controllerDir: self::DIR));
            $this->assertSame('index', (string) $this->runRequest($dispatcher, '/.well-known')->getBody());
            foreach (['.env', '.env.local'] as $name) {
                $this->assertSame($name, (string) $this->runRequest($dispatcher, '/download/' . $name)->getBody());
            }
            foreach (['/.env', '/index/.git'] as $path) {
                $response = $this->runRequest($dispatcher, $path);
                $this->assertSame(404, $response->getStatusCode());
                $this->assertSame('', (string) $response->getBody());
            }
        }
    }

    public function testMethodCaseIsSignificantForRoutesAndRestActions(): void
    {
        $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX, controllerDir: self::DIR));
        $this->assertSame('MiXeD', (string) $this->runRequest($dispatcher, '/custom', 'MiXeD')->getBody());
        $this->assertSame(405, $this->runRequest($dispatcher, '/custom', 'MIXED')->getStatusCode());
        foreach (['get', 'head'] as $method) {
            $response = $this->runRequest($dispatcher, '/resource', $method);
            $this->assertSame(405, $response->getStatusCode());
            $this->assertSame('GET', $response->getHeaderLine('Allow'));
        }
        $this->assertSame('product', (string) $this->runRequest($dispatcher, '/product/detail', 'GET')->getBody());
        $this->assertSame(404, $this->runRequest($dispatcher, '/product/detail', 'get')->getStatusCode());
    }

    public function testMappingAndFallbackAreFormattedOnlyOnce(): void
    {
        foreach ([true, false] as $mode) {
            $dispatcher = new class(new DispatcherConfig(self::PREFIX, pathInfoMode: $mode, controllerDir: self::DIR)) extends Dispatcher {
                protected function controllerExecutor(Request $request, Response $response, string $path)
                {
                    $response->write($path);
                }
            };
            foreach (['/a/b.v1.html' => '/a/b.v1', '/api/index/index' => '/api/index',
                '/double' => '/a/b.v1', '/function' => '/time', '/zero' => '/0'] as $path => $result) {
                $this->assertSame($result, (string) $this->runRequest($dispatcher, $path)->getBody());
            }
        }
    }

    public function testOnlyNonemptyStringCallbackSelectsController(): void
    {
        $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX, controllerDir: self::DIR));
        foreach ([false, true, '', null, 42, '/index/hello'] as $value) {
            $request = (new Request())->withAttribute('return', $value);
            $request->getUri()->withPath('/stop');
            $response = new Response();
            $dispatcher->dispatch($request, $response);
            $this->assertSame($value === '/index/hello' ? 'stophello' : 'stop', (string) $response->getBody());
        }
    }

    public function testMethodMismatchNeverFallsBackAndHeadUsesActualMethod(): void
    {
        foreach ([true, false] as $global) {
            $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX, globalMode: $global, controllerDir: self::DIR));
            $response = $this->runRequest($dispatcher, '/index/hello');
            $this->assertSame(405, $response->getStatusCode());
            $this->assertSame('POST, PUT', $response->getHeaderLine('Allow'));
            $this->assertSame($global ? 404 : 200, $this->runRequest($dispatcher, '/index/hello.html')->getStatusCode());
            $this->assertSame('product', (string) $this->runRequest($dispatcher, '/resource')->getBody());
            $this->assertSame(404, $this->runRequest($dispatcher, '/resource', 'HEAD')->getStatusCode());
            $this->assertSame('HEAD', $this->runRequest($dispatcher, '/explicit', 'HEAD')->getHeaderLine('x-method'));
            $this->assertSame(404, $this->runRequest($dispatcher, '*', 'OPTIONS')->getStatusCode());
        }
    }

    public function testCallbacksKeepIdentityAndTakeOverDefaults(): void
    {
        $handler = new class {
            public function deny(Request $request, Response $response, array $methods): void
            {
                $response->withStatus(403)->write(implode('|', $methods));
            }
        };
        $missing = static fn () => 'index/hello';
        $config = new DispatcherConfig(self::PREFIX, globalMode: true, controllerDir: self::DIR);
        $config->setRouterNotFoundCallBack($missing)->setMethodNotAllowCallBack([$handler, 'deny']);
        $this->assertSame([$handler, 'deny'], $config->getMethodNotAllowCallBack());
        $this->assertSame($missing, $config->getRouterNotFoundCallBack());
        $dispatcher = new Dispatcher($config);
        $this->assertSame('hello', (string) $this->runRequest($dispatcher, '/unknown')->getBody());
        $response = $this->runRequest($dispatcher, '/index/hello');
        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame('POST|PUT', (string) $response->getBody());
        $this->assertFalse($response->hasHeader('Allow'));
    }

    public function testDepthAndInvalidCandidates(): void
    {
        $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX, maxDepth: 0, controllerDir: self::DIR));
        $this->assertSame('hello', (string) $this->runRequest($dispatcher, '/hello')->getBody());
        $this->assertSame(404, $this->runRequest($dispatcher, '/orderReport/detail')->getStatusCode());
        $this->expectException(\InvalidArgumentException::class);
        new DispatcherConfig(maxDepth: -1);
    }

    public static function controllerDirectories(): iterable
    {
        yield 'Composer' => [''];
        yield 'FileMap' => [self::DIR];
    }

    #[DataProvider('controllerDirectories')]
    public function testLookupSkipsInvalidClassesButStopsAtFirstController(string $directory): void
    {
        $dispatcher = new Dispatcher(new DispatcherConfig(self::PREFIX, controllerDir: $directory));
        foreach ([
            '/base' => 'base-index',
            '/base-alias' => 'base-index',
            '/router' => 'router-action',
            '/router-alias' => 'router-action',
            '/hidden' => 'hidden-action',
        ] as $path => $expected) {
            $response = $this->runRequest($dispatcher, $path);
            $this->assertSame(200, $response->getStatusCode(), $path);
            $this->assertSame($expected, (string) $response->getBody(), $path);
        }

        // OrderReport is a valid controller without index(). Do not try Index::orderReport().
        $response = $this->runRequest($dispatcher, '/orderReport');
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('constructor failed');
        $this->runRequest($dispatcher, '/broken');
    }

    public function testMissingRouterAndExceptionBoundaries(): void
    {
        $this->assertSame(404, $this->runRequest(new Dispatcher(), '*', 'OPTIONS')->getStatusCode());
        $config = new DispatcherConfig(self::PREFIX, controllerDir: self::DIR);
        $config->setHttpExceptionHandler(static function ($error, $request, $response) {
            $response->withStatus(500)->write($error::class);
            return '/index/hello';
        });
        $dispatcher = new Dispatcher($config);
        $this->assertSame(RouterError::class, (string) $this->runRequest($dispatcher, '/blank')->getBody());
        $this->assertSame(\RuntimeException::class, (string) $this->runRequest($dispatcher, '/index/exception')->getBody());
        $this->expectExceptionMessage('controller error');
        $this->runRequest(new Dispatcher(new DispatcherConfig(self::PREFIX, controllerDir: self::DIR)), '/index/exception');
    }

    public function testInitializationCanRetryAndAppliesConfigBeforeFirstMatch(): void
    {
        Fixtures\Init\Router::$attempts = 0;
        $config = new DispatcherConfig(__NAMESPACE__ . '\\Fixtures\\Init');
        $config->setHttpExceptionHandler(static fn () => self::fail('Initialization should escape'));
        $config->setRouterNotFoundCallBack(static fn () => self::fail('Callback should be cleared'));
        $dispatcher = new Dispatcher($config);
        try {
            $this->runRequest($dispatcher, '/ready.html');
            $this->fail('Expected initialization failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('initialization', $e->getMessage());
        }
        $this->assertSame('ready', (string) $this->runRequest($dispatcher, '/ready.html')->getBody());
        $this->assertSame(204, $this->runRequest($dispatcher, '*', 'OPTIONS')->getStatusCode());
        $this->assertSame(404, $this->runRequest($dispatcher, '/missing')->getStatusCode());
        $this->assertSame(2, Fixtures\Init\Router::$attempts);
    }
}
