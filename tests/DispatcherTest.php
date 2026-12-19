<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\Dispatcher;
use EasySwoole\Http\Message\Uri;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use PHPUnit\Framework\TestCase;

class DispatcherTest extends TestCase
{
    private const CONTROLLER_NAMESPACE = 'EasySwoole\\Http\\Tests\\Fixtures\\Dispatch';

    public function testControllerActionCanBeDispatched(): void
    {
        $response = $this->dispatch('/index/hello');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('hello', (string) $response->getBody());
    }

    public function testCallableRouteCanStopControllerDispatch(): void
    {
        $response = $this->dispatch('/route');

        $this->assertSame('route', (string) $response->getBody());
    }

    public function testStringRouteCanForwardToController(): void
    {
        $request = $this->request('/forward');
        $response = new Response();
        (new Dispatcher(self::CONTROLLER_NAMESPACE))->dispatch($request, $response);

        $this->assertSame(0, $request->__getForwardCount());
        $this->assertSame('hello', (string) $response->getBody());
    }

    public function testControllerCanForwardToAnotherAction(): void
    {
        $request = $this->request('/index/forward');
        $response = new Response();
        (new Dispatcher(self::CONTROLLER_NAMESPACE))->dispatch($request, $response);

        $this->assertSame(1, $request->__getForwardCount());
        $this->assertSame('hello', (string) $response->getBody());
    }

    public function testNormalizedSelfForwardDoesNotRedispatch(): void
    {
        $request = $this->request('/index/forwardToSelf');
        (new Dispatcher(self::CONTROLLER_NAMESPACE))->dispatch($request, new Response());
        $this->assertSame(0, $request->__getForwardCount());
    }

    public function testForwardLimitIsPerRequestAndCheckedBeforeChangingPath(): void
    {
        $errors = [];
        $dispatcher = new Dispatcher(self::CONTROLLER_NAMESPACE);
        $dispatcher->setHttpExceptionHandler(function (\Throwable $error) use (&$errors) {
            $errors[] = $error->getMessage();
        });
        $request = $this->request('/index/loopA');
        $dispatcher->dispatch($request, new Response());
        $this->assertSame(['Maximum forward count exceeded (10)'], $errors);
        $this->assertSame(10, $request->__getForwardCount());
        $this->assertSame('/index/loopA', $request->getUri()->getPath());

        $next = $this->request('/index/loopA');
        $next->withQueryParams(['stop' => 10]);
        $response = new Response();
        $this->assertSame(0, $next->__getForwardCount());
        $dispatcher->dispatch($next, $response);
        $this->assertSame('done', (string) $response->getBody());
        $this->assertSame(10, $next->__getForwardCount());
        $this->assertCount(1, $errors);
    }

    public function testRethrownForwardLimitIsHandledOnlyOnce(): void
    {
        $dispatcher = new Dispatcher(self::CONTROLLER_NAMESPACE);
        $calls = 0;
        $dispatcher->setHttpExceptionHandler(function (\Throwable $error) use (&$calls) {
            ++$calls;
            throw $error;
        });
        try {
            $dispatcher->dispatch($this->request('/index/loopA'), new Response());
            $this->fail('Expected the forward limit exception');
        } catch (\EasySwoole\Http\Exception\Exception $error) {
            $this->assertSame('Maximum forward count exceeded (10)', $error->getMessage());
            $this->assertSame(1, $calls);
        }
    }

    public function testMissingActionReturnsNotFoundResponse(): void
    {
        $response = $this->dispatch('/index/missing');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringContainsString('has not action for missing', (string) $response->getBody());
    }

    public function testExceptionCanBeHandledByDispatcher(): void
    {
        $dispatcher = new Dispatcher(self::CONTROLLER_NAMESPACE);
        $dispatcher->setHttpExceptionHandler(
            function (\Throwable $throwable, Request $request, Response $response): void {
                $response->withStatus(500)->write($throwable->getMessage());
            }
        );
        $response = new Response();

        $dispatcher->dispatch($this->request('/index/exception'), $response);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('controller error', (string) $response->getBody());
    }

    public function testDefaultDispatcherDoesNotAccessUninitializedNamespace(): void
    {
        $response = new Response();
        (new Dispatcher())->dispatch($this->request('/'), $response);

        $this->assertSame(404, $response->getStatusCode());
    }

    private function dispatch(string $path): Response
    {
        $response = new Response();
        (new Dispatcher(self::CONTROLLER_NAMESPACE))->dispatch($this->request($path), $response);
        return $response;
    }

    private function request(string $path): Request
    {
        $request = new Request();
        $request->withMethod('GET')->withUri(new Uri($path));
        return $request;
    }
}
