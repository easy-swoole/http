<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\AbstractInterface\Controller;
use EasySwoole\Http\AbstractInterface\REST;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use PHPUnit\Framework\TestCase;

class ControllerTest extends TestCase
{
    public function testActionAndAfterActionHooksRun(): void
    {
        $response = new Response();
        $controller = new ControllerFixture(new Request(), $response, 'action');

        $this->assertNull($controller->__hook());
        $this->assertSame('action', (string) $response->getBody());
        $this->assertSame(['action'], $controller->afterActions);
    }

    public function testOnRequestCanPreventAction(): void
    {
        $response = new Response();
        $controller = new ControllerFixture(new Request(), $response, 'action');
        $controller->allowRequest = false;

        $controller->__hook();

        $this->assertSame('', (string) $response->getBody());
        $this->assertSame(['action'], $controller->afterActions);
    }

    public function testMissingActionUsesNotFoundHandler(): void
    {
        $response = new Response();
        $controller = new ControllerFixture(new Request(), $response, 'missing');

        $controller->__hook();

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('', (string) $response->getBody());
    }

    public function testActionExceptionIsPassedToControllerExceptionHandler(): void
    {
        $controller = new ControllerFixture(new Request(), new Response(), 'failure');

        $controller->__hook();

        $this->assertSame(['action failed'], $controller->exceptions);
        $this->assertSame(['failure'], $controller->afterActions);
    }

    public function testRequiredArgumentsExcludedFromDefaultActions(): void
    {
        $response = new Response();
        $controller = new ControllerFixture(new Request(), $response, 'withArguments');

        $controller->__hook();

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testInvalidJsonResultThrowsJsonException(): void
    {
        $controller = new ControllerFixture(new Request(), new Response(), 'jsonResult');

        $this->expectException(\JsonException::class);
        $this->expectExceptionCode(JSON_ERROR_INF_OR_NAN);
        $controller->jsonResult(NAN);
    }

    public function testFailedJsonEncodingCallsExceptionHandlerAndLeavesResponseUntouched(): void
    {
        $response = new Response();
        $response->write('existing');
        $controller = new ControllerFixture(new Request(), $response, 'jsonResult');

        $this->assertNull($controller->__hook());
        $this->assertCount(1, $controller->exceptions);
        $this->assertSame(['jsonResult'], $controller->afterActions);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Content-type'));
        $this->assertSame('existing', (string) $response->getBody());
    }

    public function testEndedResponseSkipsJsonEncoding(): void
    {
        $response = new Response();
        $response->end();
        $controller = new ControllerFixture(new Request(), $response, 'jsonResult');

        $this->assertFalse($controller->jsonResult(NAN));
    }

    public function testActionAndAfterActionErrorsEachReachHandlerOnce(): void
    {
        $controller = new ControllerFixture(new Request(), new Response(), 'failure');
        $controller->failAfterAction = true;
        $controller->__hook();
        $this->assertSame(['action failed', 'after failed'], $controller->exceptions);
        $this->assertSame(['failure'], $controller->afterActions);
    }

    public function testUnhandledAfterExceptionPreservesOriginal(): void
    {
        $controller = new class(new Request(), new Response(), 'fail') extends Controller {
            public function fail(): void
            {
                throw new \RuntimeException('action');
            }

            protected function afterAction(?string $actionName): void
            {
                throw new \RuntimeException('after');
            }
        };
        try {
            $controller->__hook();
            $this->fail('Expected exception chain');
        } catch (\RuntimeException $e) {
            $this->assertSame('after', $e->getMessage());
            $this->assertSame('action', $e->getPrevious()->getMessage());
        }
    }

    public function testActionSelectionAndReservedNames(): void
    {
        $fixture = new class(new Request(), new Response(), 'executeAction') extends ControllerFixture {
            public function executeAction(): void {}
            public function __hidden(): void {}
            public static function hidden(): void {}
            public function JSON(): array { return []; }
            public function optional(...$values): void {}
        };
        $actions = \EasySwoole\Http\ActionCache::getActions($fixture::class);
        $this->assertEqualsCanonicalizing(
            ['action', 'failure', 'jsonResult', 'executeAction', 'optional'],
            array_keys($actions)
        );
        $this->assertSame($actions, \EasySwoole\Http\ActionCache::getActions($fixture::class));
        $this->assertArrayNotHasKey('optional', \EasySwoole\Http\ActionCache::getActions(ControllerFixture::class));
        $this->assertTrue((new \ReflectionMethod(Controller::class, 'getActionName'))->isFinal());
    }

    public function testCustomExecutionBindsArgumentsWithoutDefaultActionCache(): void
    {
        $request = new Request();
        $request->setRouteParams(['id' => '42']);
        $response = new Response();
        $controller = new class($request, $response, 'withArguments') extends ControllerFixture {
            protected function __executeAction(?string $action): void
            {
                if ($action === 'withArguments') {
                    $this->withArguments('invoice', (int) $this->request()->getRouteParam('id'));
                }
            }
        };
        $controller->__hook();
        $this->assertSame('invoice-42', (string) $response->getBody());
        $this->assertSame(['withArguments'], $controller->afterActions);
        foreach ([\EasySwoole\Http\ActionCache::class, \EasySwoole\Http\ReflectionCache::class] as $cache) {
            foreach ((new \ReflectionClass($cache))->getStaticProperties() as $entries) {
                $this->assertArrayNotHasKey($controller::class, $entries);
            }
        }
    }

    public function testJsonAndXmlUseBoundStreamAndXmlDoesNotReuseMutableObject(): void
    {
        $request = new Request();
        $request->withBody(new \EasySwoole\Http\Message\StringStream('{"id":7}'));
        $response = new Response();
        $response->withHeader('content-type', 'plain');
        $controller = new class($request, $response, 'show') extends Controller {
            public function show(): void
            {
                $this->writeJson(201, $this->json(), '好/ok');
            }
        };
        $controller->__hook();
        $this->assertSame(['application/json;charset=utf-8'], $response->getHeaders()['content-type']);
        $this->assertSame('{"code":201,"result":{"id":7},"msg":"好/ok"}', (string) $response->getBody());

        $request = new Request();
        $request->withBody(new \EasySwoole\Http\Message\StringStream('<root><name>Li</name></root>'));
        $controller = new class($request, new Response(), 'read') extends Controller {
            public function read(): mixed
            {
                return $this->xml();
            }
        };
        $controller->read()->name = 'Wang';
        $this->assertSame('Li', (string) $controller->read()->name);
    }

    public function testRestUsesSameFinalNameInHooksAndActionIncludingZero(): void
    {
        foreach ([['GET', '0', 'GET0'], ['POST', 'save', 'POSTSave'], ['HEAD', '0', 'HEAD0']] as [$method, $action, $name]) {
            $controller = new class((new Request())->withMethod($method), new Response(), $action) extends REST {
                public array $events = [];

                protected function onRequest(?string $action): ?bool
                {
                    $this->events[] = $action;
                    return true;
                }

                public function GET0(): void
                {
                    $this->events[] = $this->getActionName();
                }

                public function POSTSave(): void
                {
                    $this->events[] = $this->getActionName();
                }

                protected function actionNotFound(?string $action)
                {
                    $this->events[] = 'missing:' . $action;
                }

                protected function afterAction(?string $actionName): void
                {
                    $this->events[] = $actionName;
                }
            };
            $controller->__hook();
            $this->assertSame([$name, $method === 'HEAD' ? 'missing:' . $name : $name, $name], $controller->events);
        }
    }

    public function testRestControllerMapsMethodToAction(): void
    {
        $request = new Request();
        $request->withMethod('GET');
        $response = new Response();
        $controller = new RestFixture($request, $response, 'index');

        $controller->__hook();

        $this->assertSame('get-index', (string) $response->getBody());
    }
}

class ControllerFixture extends Controller
{
    public bool $allowRequest = true;
    public bool $failAfterAction = false;
    public array $afterActions = [];
    public array $exceptions = [];

    public function action(): void
    {
        $this->response()->write('action');
    }

    public function withArguments(string $first, int $second): void
    {
        $this->response()->write($first . '-' . $second);
    }

    public function failure(): void
    {
        throw new \RuntimeException('action failed');
    }

    public function jsonResult($value = NAN): bool
    {
        return $this->writeJson(201, $value);
    }

    protected function onRequest(?string $action): ?bool
    {
        return $this->allowRequest;
    }

    protected function afterAction(?string $actionName): void
    {
        $this->afterActions[] = $actionName;
        if ($this->failAfterAction) {
            throw new \RuntimeException('after failed');
        }
    }

    protected function onException(\Throwable $throwable): void
    {
        $this->exceptions[] = $throwable->getMessage();
    }
}

class RestFixture extends REST
{
    public function GETIndex(): void
    {
        $this->response()->write('get-index');
    }
}
