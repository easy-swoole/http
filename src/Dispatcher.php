<?php

namespace EasySwoole\Http;

use EasySwoole\Http\AbstractInterface\Controller;
use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\Exception\RouterError;
use FastRoute\Dispatcher as Matcher;

class Dispatcher
{
    private const CLASS_SEGMENT = '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D';

    /** null until initialized, false if no Router exists. */
    private Matcher|false|null $matcher = null;

    public function __construct(private readonly DispatcherConfig $config = new DispatcherConfig())
    {
    }

    public function getConfig(): DispatcherConfig
    {
        return $this->config;
    }

    private function initRouter(): void
    {
        if ($this->matcher !== null) {
            return;
        }

        $config = $this->config;
        $prefix = $config->getNamespacePrefix();
        $class = $prefix === '' ? 'Router' : $prefix . '\\Router';
        if (!class_exists($class)) {
            $this->matcher = false;
            return;
        }
        if (!is_subclass_of($class, RouterInterface::class)) {
            throw new RouterError("{$class} must implement RouterInterface");
        }

        $this->matcher = \FastRoute\simpleDispatcher(
            static function (\FastRoute\RouteCollector $routes) use ($class, $config): void {
                $class::initialize($routes, $config);
            }
        );
    }

    public function dispatch(Request $request, Response $response): void
    {
        $this->initRouter();
        try {
            $path = $this->resolveRoute($request, $response);
            if ($path !== null) {
                $this->controllerExecutor($request, $response, $path);
            }
        } catch (\Throwable $error) {
            $this->onException($error, $request, $response);
        }
    }

    protected function onException(\Throwable $throwable, Request $request, Response $response)
    {
        $handler = $this->config->getHttpExceptionHandler();
        if ($handler === null) {
            throw $throwable;
        }
        $handler($throwable, $request, $response);
    }

    private function resolveRoute(Request $request, Response $response): ?string
    {
        $path = $request->getUri()->getPath();
        if ($path !== '*') {
            $path = UrlParser::requestPath($path);
        }

        $formatted = null;
        $routeInfo = [Matcher::NOT_FOUND];
        if ($this->matcher) {
            if ($path !== '*' && $this->config->isPathInfoMode()) {
                $formatted = UrlParser::pathInfo($path);
            }
            $routeInfo = $this->matcher->dispatch($request->getMethod(), $formatted ?? $path);
        }

        switch ($routeInfo[0]) {
            case Matcher::FOUND:
                $request->setRouteParams($routeInfo[2]);
                $handler = $routeInfo[1];
                if ($handler === '') {
                    throw new RouterError('Route target cannot be empty');
                }
                $target = is_string($handler) ? $handler : $handler($request, $response);
                break;

            case Matcher::METHOD_NOT_ALLOWED:
                $allowed = array_values(array_unique($routeInfo[1]));
                $handler = $this->config->getMethodNotAllowCallBack();
                if ($handler === null) {
                    $response->withStatus(405)->withHeader('Allow', implode(', ', $allowed));
                    return null;
                }
                $target = $handler($request, $response, $allowed);
                break;

            default:
                $handler = $this->config->getRouterNotFoundCallBack();
                if ($handler === null) {
                    if ($path === '*' || $this->config->isGlobalMode()) {
                        $response->withStatus(404);
                        return null;
                    }
                    return $formatted ?? UrlParser::pathInfo($path);
                }
                $target = $handler($request, $response);
        }

        if (!is_string($target) || $target === '') {
            return null;
        }
        return UrlParser::pathInfo(UrlParser::requestPath($target));
    }

    protected function controllerExecutor(Request $request, Response $response, string $path)
    {
        $selected = $this->resolveController($path);
        if ($selected === null) {
            $response->withStatus(404);
            return;
        }

        [$class, $action] = $selected;
        (new $class($request, $response, $action))->__hook();
    }

    /** @return array{class-string<Controller>, string}|null */
    private function resolveController(string $path): ?array
    {
        $segments = array_values(array_filter(explode('/', $path), 'strlen'));
        $depth = $this->config->getMaxDepth();
        $count = count($segments);
        if ($count > $depth + 1) {
            return null;
        }

        // Only the last segment may be an action. Validate the common prefix once.
        $last = array_pop($segments);
        $prefix = $this->config->getNamespacePrefix();
        foreach ($segments as $segment) {
            if (!preg_match(self::CLASS_SEGMENT, $segment)) {
                return null;
            }
            $prefix = ($prefix === '' ? '' : $prefix . '\\') . ucfirst($segment);
        }

        $class = null;
        $action = 'index';
        if ($last !== null && $count <= $depth && preg_match(self::CLASS_SEGMENT, $last)) {
            $full = ($prefix === '' ? '' : $prefix . '\\') . ucfirst($last);
            $class = $this->findControllerClass($full, true);
        }
        if ($class === null) {
            $class = $this->findControllerClass($prefix, $segments !== []);
            $action = $last ?? 'index';
        }

        // Never retain the spelling supplied by a request in the worker's class cache.
        if ($class === null || !is_subclass_of($class, Controller::class)) {
            return null;
        }
        if (!(new \ReflectionClass($class))->isInstantiable()) {
            return null;
        }
        return [$class, $action];
    }

    private function findControllerClass(string $class, bool $hasSegments): ?string
    {
        if ($hasSegments && class_exists($class)) {
            return $class;
        }
        $index = $class === '' ? 'Index' : $class . '\\Index';
        return class_exists($index) ? $index : null;
    }
}
