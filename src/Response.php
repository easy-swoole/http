<?php

namespace EasySwoole\Http;

use EasySwoole\Http\Message\Status;
use Psr\Http\Message\StreamInterface;
use Swoole\Http\Response as SwooleResponse;

final class Response extends Message\Response
{
    public const STATUS_NOT_END = 0;
    public const STATUS_LOGICAL_END = 1;
    public const STATUS_REAL_END = 2;
    public const STATUS_RESPONSE_DETACH = 3;

    private const MODE_INITIAL = 0;
    private const MODE_BUFFERED = 1;
    private const MODE_CHUNK = 2;
    private const MODE_CHUNK_STARTED = 3;
    private const MODE_FILE = 4;

    private int $lifecycle = self::STATUS_NOT_END;
    private int $outputMode = self::MODE_INITIAL;
    private ?string $sendFile = null;
    private string $buffer = '';

    public function __construct(private ?SwooleResponse $response = null)
    {
        parent::__construct();
        $this->withAddedHeader('Server', 'EasySwoole');
    }

    public function getSwooleResponse()
    {
        return $this->response;
    }

    private function requireNative(): SwooleResponse
    {
        return $this->response ?? throw new \LogicException('No Swoole response bound');
    }

    private function assertMode(int $mode): void
    {
        if ($this->lifecycle !== self::STATUS_NOT_END) {
            throw new \LogicException('Response already ended');
        }
        if ($this->outputMode === self::MODE_INITIAL
            || ($mode === self::MODE_BUFFERED && $this->outputMode === self::MODE_BUFFERED)
            || ($mode === self::MODE_CHUNK && $this->isChunk())) {
            return;
        }
        throw new \LogicException('Conflicting response output mode');
    }

    /** 放弃尚未提交的响应，保留原生绑定。拒绝重置时不改变任何状态。 */
    public function reset(): bool
    {
        if (!$this->canModifyMetadata()) {
            return false;
        }

        $this->resetMessage();
        $this->withStatus(200);
        $this->withAddedHeader('Server', 'EasySwoole');
        $this->buffer = '';
        $this->sendFile = null;
        $this->outputMode = self::MODE_INITIAL;
        return true;
    }

    public function withBody(StreamInterface $body)
    {
        $this->assertMode(self::MODE_BUFFERED);
        parent::withBody($body);
        $this->buffer = '';
        $this->outputMode = self::MODE_BUFFERED;
        return $this;
    }

    public function write(string $str)
    {
        if ($this->lifecycle !== self::STATUS_NOT_END) {
            return false;
        }
        if ($this->outputMode === self::MODE_FILE) {
            throw new \LogicException('Cannot write after selecting a file');
        }
        if ($str === '') {
            return true;
        }
        return $this->isChunk() ? $this->writeChunk($str) : $this->writeBuffer($str);
    }

    private function writeBuffer(string $data): bool
    {
        $this->outputMode = self::MODE_BUFFERED;
        $body = $this->getInitializedBody();
        if ($body === null) {
            $this->buffer .= $data;
            return true;
        }

        $this->writeStream($body, $data);
        return true;
    }

    private function writeStream(StreamInterface $body, string $data): void
    {
        if ($body->write($data) !== strlen($data)) {
            throw new \RuntimeException('Incomplete response write');
        }
    }

    protected function createBody(): StreamInterface
    {
        $body = new Message\Stream('');
        if ($this->buffer !== '') {
            $this->writeStream($body, $this->buffer);
            $this->buffer = '';
        }
        return $body;
    }

    public function enableChunk(): void
    {
        $this->assertMode(self::MODE_CHUNK);
        if ($this->outputMode === self::MODE_INITIAL) {
            $this->outputMode = self::MODE_CHUNK;
        }
    }

    public function isChunk(): bool
    {
        return $this->outputMode === self::MODE_CHUNK || $this->outputMode === self::MODE_CHUNK_STARTED;
    }

    private function writeChunk(string $data): bool
    {
        if ($this->outputMode === self::MODE_CHUNK_STARTED) {
            return $this->response->write($data);
        }
        if (!$this->statusAllowsBody()) {
            throw new \LogicException('Response status does not allow a body');
        }

        $native = $this->requireNative();
        try {
            if (!$this->applyHeaders($native)) {
                return false;
            }
            $this->outputMode = self::MODE_CHUNK_STARTED;
        } finally {
            // Partial metadata cannot safely be sent a second time.
            if ($this->outputMode !== self::MODE_CHUNK_STARTED) {
                $this->lifecycle = self::STATUS_REAL_END;
            }
        }
        return $native->write($data);
    }

    public function sendFile(string $sendFilePath)
    {
        $this->assertMode(self::MODE_FILE);
        if ($sendFilePath === '') {
            throw new \InvalidArgumentException('Empty download path');
        }
        if (!is_file($sendFilePath) || !is_readable($sendFilePath)) {
            throw new \RuntimeException('Expected a readable file');
        }
        $this->sendFile = $sendFilePath;
        $this->outputMode = self::MODE_FILE;
    }

    public function getSendFile(): ?string
    {
        return $this->sendFile;
    }

    private function canModifyMetadata(): bool
    {
        return $this->lifecycle === self::STATUS_NOT_END && $this->outputMode !== self::MODE_CHUNK_STARTED;
    }

    public function redirect($url, $status = Status::CODE_MOVED_TEMPORARILY): bool
    {
        if (!$this->canModifyMetadata()) {
            return false;
        }
        $this->withStatus($status)->withHeader('Location', $url);
        return true;
    }

    public function setCookie(
        string $name,
        string $value = '',
        int $expire = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httponly = false,
        string $samesite = ''
    ): bool {
        if (!$this->canModifyMetadata()) {
            return false;
        }
        $line = (new \Swoole\Http\Cookie())
            ->withName($name)->withValue($value)->withExpires($expire)
            ->withPath($path)->withDomain($domain)->withSecure($secure)
            ->withHttpOnly($httponly)->withSameSite($samesite)->toString();
        if ($line === false) {
            return false;
        }
        $this->withAddedHeader('Set-Cookie', $line);
        return true;
    }

    public function end()
    {
        if ($this->lifecycle === self::STATUS_NOT_END) {
            $this->lifecycle = self::STATUS_LOGICAL_END;
        }
    }

    public function isEndResponse()
    {
        return $this->lifecycle;
    }

    public function detach(): ?int
    {
        if (!$this->canModifyMetadata()) {
            return null;
        }
        $native = $this->requireNative();
        $fd = $native->fd;
        if (!$native->detach()) {
            return null;
        }
        $this->lifecycle = self::STATUS_RESPONSE_DETACH;
        return $fd;
    }

    public static function createFromFd(int $fd): Response
    {
        $native = SwooleResponse::create($fd);
        if ($native === false) {
            throw new \RuntimeException('Cannot create Swoole response');
        }
        return new self($native);
    }

    private function statusAllowsBody(): bool
    {
        return !in_array($this->getStatusCode(), [204, 205, 304], true);
    }

    private function applyHeaders(SwooleResponse $native): bool
    {
        if (!$native->status($this->getStatusCode(), $this->getReasonPhrase())) {
            return false;
        }

        foreach ($this->getHeaders() as $name => $values) {
            $value = count($values) === 1 ? $values[0] : $values;
            if (!$native->header((string) $name, $value)) {
                return false;
            }
        }
        return true;
    }

    /** 最多提交一次。返回值只表示本次提交结果，不汇总此前的分块写入。 */
    public function send(): bool
    {
        if ($this->lifecycle >= self::STATUS_REAL_END) {
            return false;
        }
        $native = $this->requireNative();
        $this->lifecycle = self::STATUS_REAL_END;
        if ($this->outputMode === self::MODE_CHUNK_STARTED) {
            return $native->end();
        }

        $content = null;
        $file = null;
        if ($this->outputMode !== self::MODE_CHUNK && $this->statusAllowsBody()) {
            if ($this->outputMode === self::MODE_FILE) {
                $file = $this->sendFile;
            } else {
                $body = $this->getInitializedBody();
                $content = $body === null ? $this->buffer : (string) $body;
            }
        }
        if (!$this->applyHeaders($native)) {
            return false;
        }

        return match (true) {
            $file !== null => $native->sendfile($file),
            $content !== null => $native->end($content),
            default => $native->end(),
        };
    }
}
