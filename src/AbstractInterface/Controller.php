<?php

namespace EasySwoole\Http\AbstractInterface;

use EasySwoole\Http\ActionCache;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;

abstract class Controller
{
    private ?array $json = null;

    public function __construct(
        private Request $request,
        private Response $response,
        private readonly ?string $actionName
    ) {
    }

    protected function request(): Request
    {
        return $this->request;
    }

    protected function response(): Response
    {
        return $this->response;
    }

    final protected function getActionName(): ?string
    {
        return $this->actionName;
    }

    final public function __hook(): void
    {
        $action = $this->actionName;
        try {
            $this->__executeAction($action);
        } catch (\Throwable $error) {
            $this->onException($error);
        } finally {
            try {
                $this->afterAction($action);
            } catch (\Throwable $error) {
                $this->onException($error);
            }
        }
    }

    protected function __executeAction(?string $action): void
    {
        if ($this->onRequest($action) === false) {
            return;
        }
        if ($action === null || !isset(ActionCache::getActions(static::class)[$action])) {
            $this->actionNotFound($action);
            return;
        }
        $this->{$action}();
    }

    protected function onRequest(?string $action): ?bool
    {
        return null;
    }

    protected function actionNotFound(?string $action)
    {
        $this->response()->withStatus(404);
    }

    protected function afterAction(?string $actionName): void
    {
    }

    protected function onException(\Throwable $throwable): void
    {
        throw $throwable;
    }

    protected function writeJson($statusCode = 200, $result = null, $msg = null)
    {
        $response = $this->response();
        if ($response->isEndResponse()) {
            return false;
        }

        $json = json_encode(
            ['code' => $statusCode, 'result' => $result, 'msg' => $msg],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        $response->withStatus($statusCode);
        $response->withHeader('Content-Type', 'application/json;charset=utf-8');
        return $response->write($json);
    }

    protected function json(): array
    {
        if ($this->json === null) {
            $data = json_decode((string) $this->request()->getBody(), true);
            $this->json = is_array($data) ? $data : [];
        }
        return $this->json;
    }

    protected function xml($options = LIBXML_NOERROR | LIBXML_NOCDATA, string $className = 'SimpleXMLElement')
    {
        return simplexml_load_string((string) $this->request()->getBody(), $className, $options);
    }
}
