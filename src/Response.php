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
use Swoole\Http\Response as SwooleResponse;

class Response extends MessageResponse
{
    private $response;
    const STATUS_NOT_END = 0;
    const STATUS_LOGICAL_END = 1;
    const STATUS_REAL_END = 2;
    const STATUS_RESPONSE_DETACH = 3;

    private $sendFile = null;
    private $isEndResponse = self::STATUS_NOT_END;//1 逻辑end  2真实end 3分离响应
    private $isChunk = false;
    private bool $headersApplied = false;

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

    private function applyHeaders(): void
    {
        if ($this->headersApplied) {
            return;
        }
        $this->response->status($this->getStatusCode());
        foreach ($this->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $this->response->header($name, $value);
            }
        }
        foreach ($this->getCookies() as $cookie) {
            $this->response->cookie(...$cookie);
        }
        $this->headersApplied = true;
    }

    function __response():bool
    {
        if ($this->isEndResponse >= self::STATUS_REAL_END) {
            $this->response = null;
            return false;
        }

        // 即使提交失败也可能已经发送了部分数据，不能重复提交。
        $this->isEndResponse = self::STATUS_REAL_END;
        $this->applyHeaders();
        $write = (string) $this->getBody();
        $written = true;
        if ($write !== '' && $this->isChunk) {
            $written = $this->response->write($write);
            $write = null;
        }

        $ended = $this->sendFile != null
            ? $this->response->sendfile($this->sendFile)
            : $this->response->end($write);
        return $written && $ended;
    }

    function isEndResponse()
    {
        return $this->isEndResponse;
    }

    function write(string $str){
        if ($this->isEndResponse()) {
            return false;
        }
        if ($this->isChunk) {
            $this->applyHeaders();
            return $this->getSwooleResponse()->write($str);
        }
        return $this->getBody()->write($str) === strlen($str);
    }

    function redirect($url,$status = Status::CODE_MOVED_TEMPORARILY):bool
    {
        if(!$this->isEndResponse()){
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
        if(!$this->isEndResponse()){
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
     * @param bool $isChunk
     */
    public function setIsChunk(bool $isChunk): void
    {
        $this->isChunk = $isChunk;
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
