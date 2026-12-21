<?php

namespace EasySwoole\Http;

use EasySwoole\Http\AbstractInterface\Controller;
use EasySwoole\Http\AbstractInterface\RouterInterface;
use EasySwoole\Http\Exception\RouterError;
use FastRoute\Dispatcher as Matcher;
use Swoole\Coroutine\Channel;

class Dispatcher
{
    private const CLASS_SEGMENT = '/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D';

    /** null until initialized, false if no Router exists. */
    private Matcher|false|null $matcher = null;
    private ?Channel $waitInit = null;

    /** @var array<string, string>|null Null uses autoload directly. An empty map allows no controllers. */
    private ?array $controllerMap = null;

    public function __construct(private readonly DispatcherConfig $config = new DispatcherConfig())
    {
    }

    public function getConfig(): DispatcherConfig
    {
        return $this->config;
    }

    public function initialize(): void
    {
        if ($this->matcher !== null) {
            return;
        }

        if ($this->waitInit !== null) {
            $channel = $this->waitInit;
            $channel->pop();
            if ($channel->errCode !== SWOOLE_CHANNEL_CLOSED || $this->matcher === null) {
                throw new \RuntimeException('Dispatcher not initialized');
            }
            return;
        }

        $channel = $this->waitInit = new Channel(1);
        try {
            $map = $this->buildControllerMap();
            $matcher = $this->buildRouter();

            // Publish both results together. A false matcher is a ready dispatcher.
            $this->controllerMap = $map;
            $this->matcher = $matcher;
        } finally {
            // close() can resume waiters immediately, including a retry after failure.
            $this->waitInit = null;
            $channel->close();
        }
    }

    /** @return array<string, string>|null */
    private function buildControllerMap(): ?array
    {
        $dir = $this->config->getControllerDir();
        if ($dir === '') {
            return null;
        }

        $prefix = $this->config->getNamespacePrefix();
        $prefix = $prefix === '' ? '' : $prefix . '\\';
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        $map = [];
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || !$file->isFile()) {
                continue;
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '\\', substr($files->getSubPathname(), 0, -4));
            $key = strtolower($relative);
            $class = $prefix . $relative;
            if (isset($map[$key])) {
                throw new RouterError("Conflicting controller files for {$class} and {$map[$key]}");
            }
            $map[$key] = $class;
        }
        return $map;
    }

    private function buildRouter(): Matcher|false
    {
        $config = $this->config;
        $prefix = $config->getNamespacePrefix();
        $class = $prefix === '' ? 'Router' : $prefix . '\\Router';
        if (!class_exists($class)) {
            return false;
        }
        if (!is_subclass_of($class, RouterInterface::class)) {
            throw new RouterError("{$class} must implement RouterInterface");
        }

        return \FastRoute\simpleDispatcher(
            static function (\FastRoute\RouteCollector $routes) use ($class, $config): void {
                $class::initialize($routes, $config);
            }
        );
    }

    public function dispatch(Request $request, Response $response): void
    {
        if ($this->matcher === null) {
            $this->initialize();
        }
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
        foreach ($segments as $segment) {
            if (!preg_match(self::CLASS_SEGMENT, $segment)) {
                return null;
            }
        }

        $parent = implode('\\', $segments);
        $class = null;
        $action = 'index';
        if ($last !== null && $count <= $depth && preg_match(self::CLASS_SEGMENT, $last)) {
            $class = $this->findControllerClass($parent === '' ? $last : $parent . '\\' . $last);
        }
        if ($class === null) {
            $class = $this->findControllerClass($parent);
            $action = $last ?? 'index';
        }

        return $class === null ? null : [$class, $action];
    }

    /** @return class-string<Controller>|null */
    private function findControllerClass(string $relative): ?string
    {
        if ($relative === '') {
            return $this->loadControllerClass('Index');
        }
        return $this->loadControllerClass($relative) ?? $this->loadControllerClass($relative . '\\Index');
    }

    /** @return class-string<Controller>|null */
    private function loadControllerClass(string $relative): ?string
    {
        if ($this->controllerMap === null) {
            $prefix = $this->config->getNamespacePrefix();
            $class = ($prefix === '' ? '' : $prefix . '\\') . ucwords($relative, '\\');
        } else {
            $class = $this->controllerMap[strtolower($relative)] ?? null;
        }

        if ($class === null || !is_subclass_of($class, Controller::class)) {
            return null;
        }
        $reflection = new \ReflectionClass($class);
        return $reflection->isInstantiable() ? $reflection->getName() : null;
    }
}
