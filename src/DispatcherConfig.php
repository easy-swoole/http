<?php

namespace EasySwoole\Http;

final class DispatcherConfig
{
    private string $namespacePrefix;
    private int $maxDepth;

    /** @var callable|null */
    private $httpExceptionHandler = null;
    /** @var callable|null */
    private $routerNotFoundCallBack = null;
    /** @var callable|null */
    private $methodNotAllowCallBack = null;

    public function __construct(
        string $namespacePrefix = '',
        int $maxDepth = 5,
        private bool $globalMode = false,
        private bool $pathInfoMode = false,
        private string $controllerDir = ''
    ) {
        $this->setNamespacePrefix($namespacePrefix);
        $this->setMaxDepth($maxDepth);
    }

    public function getNamespacePrefix(): string
    {
        return $this->namespacePrefix;
    }

    public function setNamespacePrefix(string $space): static
    {
        $this->namespacePrefix = trim($space, '\\');
        return $this;
    }

    public function getControllerDir(): string
    {
        return $this->controllerDir;
    }

    public function setControllerDir(string $controllerDir): static
    {
        $this->controllerDir = $controllerDir;
        return $this;
    }

    public function getMaxDepth(): int
    {
        return $this->maxDepth;
    }

    public function setMaxDepth(int $depth): static
    {
        if ($depth < 0) {
            throw new \InvalidArgumentException('Controller depth cannot be negative');
        }
        $this->maxDepth = $depth;
        return $this;
    }

    public function isGlobalMode(): bool
    {
        return $this->globalMode;
    }

    public function setGlobalMode(bool $globalMode): static
    {
        $this->globalMode = $globalMode;
        return $this;
    }

    public function isPathInfoMode(): bool
    {
        return $this->pathInfoMode;
    }

    public function setPathInfoMode(bool $pathInfoMode): static
    {
        $this->pathInfoMode = $pathInfoMode;
        return $this;
    }

    public function getHttpExceptionHandler(): ?callable
    {
        return $this->httpExceptionHandler;
    }

    public function setHttpExceptionHandler(?callable $handler): static
    {
        $this->httpExceptionHandler = $handler;
        return $this;
    }

    public function getRouterNotFoundCallBack(): ?callable
    {
        return $this->routerNotFoundCallBack;
    }

    public function setRouterNotFoundCallBack(?callable $routerNotFoundCallBack): static
    {
        $this->routerNotFoundCallBack = $routerNotFoundCallBack;
        return $this;
    }

    public function getMethodNotAllowCallBack(): ?callable
    {
        return $this->methodNotAllowCallBack;
    }

    public function setMethodNotAllowCallBack(?callable $call): static
    {
        $this->methodNotAllowCallBack = $call;
        return $this;
    }
}
