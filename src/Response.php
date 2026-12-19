<?php
/**
 * Created by PhpStorm.
 * User: yf
 * Date: 2018/5/24
 * Time: 下午3:43
 */

namespace EasySwoole\Http;

use EasySwoole\Http\Message\Response as MessageResponse;
use EasySwoole\Http\Message\Status;
use LogicException;
use Psr\Http\Message\StreamInterface;
use Swoole\Http\Response as SwooleResponse;

class Response extends MessageResponse
{
    private $response;
    const STATUS_NOT_END = 0;
    const STATUS_LOGICAL_END = 1;
    const STATUS_REAL_END = 2;
    const STATUS_RESPONSE_DETACH = 3;

    private const MODE_INITIAL = 0;
    private const MODE_BUFFERED = 1;
    private const MODE_CHUNK = 2;
    private const MODE_FILE = 3;

    private ?string $sendFile = null;
    private $isEndResponse = self::STATUS_NOT_END;//1 逻辑end  2真实end 3分离响应
    private int $outputMode = self::MODE_INITIAL;
    private bool $headersApplied = false;
    private bool $writeFailed = false;

    final public function __construct(SwooleResponse|null $response = null)
    {
        $this->response = $response;
        parent::__construct();
        $this->withAddedHeader('Server','EasySwoole');
    }

    function end(){
        if ($this->isEndResponse === self::STATUS_NOT_END) {
            $this->isEndResponse = self::STATUS_LOGICAL_END;
        }
    }

    private function assertEmptyBody(?StreamInterface $body): void
    {
        if ($body !== null && $body->getSize() !== 0) {
            throw new LogicException('Chunk and file output require an empty response body.');
        }
    }

    private function selectOutput(int $mode): void
    {
        if ($this->isEndResponse() || $this->writeFailed) {
            throw new LogicException('Cannot select an output mode after the response has ended or failed.');
        }
        if ($this->outputMode !== self::MODE_INITIAL && $this->outputMode !== $mode) {
            throw new LogicException('Cannot switch between buffered, chunked and file output.');
        }
        $this->assertEmptyBody($this->getInitializedBody());
        $this->outputMode = $mode;
    }

    public function withBody(StreamInterface $body)
    {
        if ($this->outputMode === self::MODE_CHUNK || $this->outputMode === self::MODE_FILE) {
            $this->assertEmptyBody($body);
        }
        return parent::withBody($body);
    }

    private function applyHeaders(): bool
    {
        if ($this->headersApplied) {
            return true;
        }
        if (!$this->response->status($this->getStatusCode())) {
            return false;
        }
        foreach ($this->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                if (!$this->response->header($name, $value)) {
                    return false;
                }
            }
        }
        foreach ($this->getCookies() as $cookie) {
            if (!$this->response->cookie(...$cookie)) {
                return false;
            }
        }
        $this->headersApplied = true;
        return true;
    }

    function __response():bool
    {
        if ($this->isEndResponse >= self::STATUS_REAL_END) {
            $this->response = null;
            return false;
        }

        // A retained stream can be written directly, bypassing write() and withBody().
        if ($this->outputMode === self::MODE_CHUNK || $this->outputMode === self::MODE_FILE) {
            $this->assertEmptyBody($this->getInitializedBody());
        }
        // 即使提交失败也可能已经发送了部分数据，不能重复提交。
        $this->isEndResponse = self::STATUS_REAL_END;
        if ($this->writeFailed || !$this->applyHeaders()) {
            $this->response->end();
            return false;
        }

        return match ($this->outputMode) {
            self::MODE_FILE => $this->response->sendfile($this->sendFile),
            self::MODE_CHUNK => $this->response->end(),
            default => $this->response->end((string) $this->getInitializedBody()),
        };
    }

    function isEndResponse()
    {
        return $this->isEndResponse;
    }

    function write(string $str){
        if ($this->isEndResponse() || $this->writeFailed) {
            return false;
        }
        if ($this->outputMode === self::MODE_FILE) {
            throw new LogicException('Cannot write response data after sendFile().');
        }
        if ($str === '') {
            return true;
        }
        if ($this->outputMode === self::MODE_CHUNK) {
            $this->assertEmptyBody($this->getInitializedBody());
            $this->writeFailed = !$this->applyHeaders() || !$this->getSwooleResponse()->write($str);
        } else {
            $written = $this->getBody()->write($str);
            if ($written > 0) {
                $this->outputMode = self::MODE_BUFFERED;
            }
            $this->writeFailed = $written !== strlen($str);
        }
        return !$this->writeFailed;
    }

    private function canSetHeaders(): bool
    {
        return !$this->isEndResponse() && !$this->headersApplied && !$this->writeFailed;
    }

    function redirect($url,$status = Status::CODE_MOVED_TEMPORARILY):bool
    {
        if ($this->outputMode === self::MODE_FILE && $this->canSetHeaders()) {
            throw new LogicException('Cannot redirect after sendFile().');
        }
        if ($this->canSetHeaders()) {
            //仅支持header重定向  不做meta定向
            $this->withStatus($status);
            $this->withHeader('Location',$url);
            return true;
        }else{
            return false;
        }
    }

    /*
     * 目前swoole不支持同键名的header   因此只能通过别的方式设置多个cookie
     */
    public function setCookie(string $name,string $value = '',int $expire = 0,string $path = '/',string $domain = '',bool $secure = false,bool $httponly = false,string $samesite = ''){
        if ($this->canSetHeaders()) {
            $this->withAddedCookie([
                $name,$value,$expire,$path,$domain,$secure,$httponly,$samesite
            ]);
            return true;
        }else{
            return false;
        }

    }

    function getSwooleResponse()
    {
        return $this->response;
    }


    function sendFile(string $sendFilePath)
    {
        if ($sendFilePath === '') {
            throw new \InvalidArgumentException('The response file path cannot be empty.');
        }
        if ($this->sendFile !== null && $this->sendFile !== $sendFilePath) {
            throw new LogicException('Cannot replace a previously selected response file.');
        }
        $this->selectOutput(self::MODE_FILE);
        $this->sendFile = $sendFilePath;
    }

    public function detach():?int
    {
        if ($this->isEndResponse >= self::STATUS_REAL_END) {
            return null;
        }
        $fd = $this->response->fd;
        if (!$this->response->detach()) {
            return null;
        }
        $this->isEndResponse = self::STATUS_RESPONSE_DETACH;
        return $fd;
    }

    /**
     * Chunk mode must be selected before writing and lasts for this response.
     */
    public function setIsChunk(bool $isChunk): void
    {
        if ($isChunk) {
            $this->selectOutput(self::MODE_CHUNK);
        } elseif ($this->outputMode === self::MODE_CHUNK) {
            throw new LogicException('Cannot disable chunked output once selected.');
        }
    }

    static function createFromFd(int $fd):Response
    {
        $resp = SwooleResponse::create($fd);
        return new Response($resp);
    }

    final public function __toString():string
    {
        return Utility::toString($this);
    }

    public function __destruct()
    {
        $this->closeBody();
        $this->response = null;
    }
}
