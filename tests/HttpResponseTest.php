<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\AbstractInterface\Controller;
use EasySwoole\Http\Message\Stream;
use EasySwoole\Http\Request;
use EasySwoole\Http\Response;
use PHPUnit\Framework\TestCase;

class HttpResponseTest extends TestCase
{
    public function testResponseIsSubmittedOnlyOnce(): void
    {
        $swooleResponse = new FakeSwooleResponse();
        $response = new Response($swooleResponse);

        $this->assertTrue($response->__response());
        $response->end();
        $this->assertSame(Response::STATUS_REAL_END, $response->isEndResponse());
        $this->assertFalse($response->__response());
        $this->assertSame(1, $swooleResponse->endCalls);
    }

    public function testEndCannotReopenDetachedResponse(): void
    {
        $native = new FakeSwooleResponse();
        $native->fd = 42;
        $response = new Response($native);

        $this->assertSame(42, $response->detach());
        $response->end();
        $this->assertSame(Response::STATUS_RESPONSE_DETACH, $response->isEndResponse());
        $this->assertNull($response->detach());
        $this->assertFalse($response->__response());
        $this->assertSame(0, $native->endCalls);
    }

    public function testFailedDetachLeavesResponseAvailable(): void
    {
        $native = new FakeSwooleResponse();
        $native->fd = 42;
        $native->fail = 'detach';
        $response = new Response($native);

        $this->assertNull($response->detach());
        $this->assertSame(Response::STATUS_NOT_END, $response->isEndResponse());
        $this->assertTrue($response->__response());
    }

    public function testFailedSubmissionIsReportedAndNeverRetried(): void
    {
        foreach (['end', 'sendfile', 'write'] as $operation) {
            $native = new FakeSwooleResponse();
            $native->fail = $operation;
            $response = new Response($native);
            if ($operation === 'sendfile') {
                $response->sendFile('/tmp/download.txt');
            } elseif ($operation === 'write') {
                $response->setIsChunk(true);
                $this->assertFalse($response->write('chunk'));
                $this->assertFalse($response->write('retry'));
            }
            $this->assertFalse($response->__response(), $operation);
            $this->assertSame(Response::STATUS_REAL_END, $response->isEndResponse());
            $this->assertFalse($response->__response());
            $this->assertSame(1, array_count_values($native->calls)[$operation]);
        }
    }

    public function testChunkJsonSetsHeadersBeforeWritingAndReportsWriteFailure(): void
    {
        $native = new FakeSwooleResponse();
        $native->fail = 'write';
        $response = new Response($native);
        $response->setIsChunk(true);
        $controller = new class(new Request(), $response, 'denied') extends Controller {
            public function denied(): bool
            {
                return $this->writeJson(401, null, 'denied');
            }
        };

        $this->assertFalse($controller->__hook());
        $this->assertSame(401, $native->statusCode);
        $this->assertContains(['Content-type', 'application/json;charset=utf-8'], $native->headers);
        $this->assertSame(['status', 'header', 'header', 'write'], $native->calls);
    }

    private function assertOutputConflict(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Expected an output mode conflict');
        } catch (\LogicException $exception) {
            $this->assertSame(\LogicException::class, $exception::class);
        }
    }

    public function testBufferedModeRejectsOtherModesAndKeepsBufferedData(): void
    {
        $native = new FakeSwooleResponse();
        $response = new Response($native);
        $response->write('A');
        $this->assertOutputConflict(fn() => $response->setIsChunk(true));
        $this->assertOutputConflict(fn() => $response->sendFile('ignored'));
        $response->write('B');
        $this->assertSame([], $native->calls);
        $this->assertTrue($response->__response());
        $this->assertSame(['AB'], $native->endedContents);
    }

    public function testFileModeRejectsOtherOutputAndKeepsOriginalFile(): void
    {
        $native = new FakeSwooleResponse();
        $response = new Response($native);
        $response->sendFile('first');
        $response->sendFile('first');
        $this->assertOutputConflict(fn() => $response->sendFile('second'));
        $this->assertOutputConflict(fn() => $response->setIsChunk(true));
        $this->assertOutputConflict(fn() => $response->write('ignored'));
        $this->assertOutputConflict(fn() => $response->redirect('/late'));
        $this->assertOutputConflict(fn() => $response->withBody(new Stream('data')));
        $this->assertTrue($response->__response());
        $this->assertSame(['first'], $native->sentFiles);
    }

    public function testEmptyFilePathIsInvalid(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Response())->sendFile('');
    }

    public function testEndedResponseCannotSelectOutput(): void
    {
        $response = new Response(new FakeSwooleResponse());
        $response->end();
        $this->assertOutputConflict(fn() => $response->sendFile('file'));
        $this->assertOutputConflict(fn() => $response->setIsChunk(true));
        $this->assertTrue($response->__response());
    }

    public function testChunkModeIsPermanentButEmptyWritesDoNotCommitHeaders(): void
    {
        $native = new FakeSwooleResponse();
        $response = new Response($native);
        $response->getBody();
        $response->write('');
        $response->setIsChunk(true);
        $response->setIsChunk(true);
        $this->assertOutputConflict(fn() => $response->setIsChunk(false));
        $this->assertOutputConflict(fn() => $response->sendFile('ignored'));
        $this->assertTrue($response->write(''));
        $this->assertSame([], $native->calls);
        $response->withStatus(201);
        $this->assertTrue($response->setCookie('first', 'yes'));
        $this->assertTrue($response->write('0'));
        $this->assertOutputConflict(fn() => $response->setIsChunk(false));
        $this->assertFalse($response->redirect('/late'));
        $this->assertFalse($response->setCookie('late'));
        $this->assertTrue($response->write('B'));
        $this->assertSame(['0', 'B'], $native->writtenContents);
        $this->assertSame(201, $native->statusCode);
        $this->assertTrue($response->__response());
        $this->assertSame([null], $native->endedContents);
    }

    public function testExternalBodyCannotBeMixedWithOtherOutput(): void
    {
        $native = new FakeSwooleResponse();
        $response = new Response($native);
        $response->withBody(new Stream('existing'));
        $this->assertOutputConflict(fn() => $response->setIsChunk(true));
        $this->assertOutputConflict(fn() => $response->sendFile('ignored'));
        $this->assertTrue($response->__response());
        $this->assertSame(['existing'], $native->endedContents);

        $native = new FakeSwooleResponse();
        $response = new Response($native);
        $body = $response->getBody();
        $response->setIsChunk(true);
        $response->write('first');
        $body->write('unexpected');
        $this->assertOutputConflict(fn() => $response->write('second'));
        $this->assertOutputConflict(fn() => $response->__response());
        $this->assertSame(0, $native->endCalls);
        $response->withBody(new Stream());
        $this->assertTrue($response->__response());
        $this->assertSame(['first'], $native->writtenContents);
        $this->assertSame([null], $native->endedContents);
    }

    public function testUnknownSizeBodyIsPreservedWhenSelectingChunkOrFile(): void
    {
        $native = new FakeSwooleResponse();
        $response = new Response($native);
        $body = $this->createMock(\Psr\Http\Message\StreamInterface::class);
        $body->method('getSize')->willReturn(null);
        $body->expects($this->once())->method('__toString')->willReturn('payload');
        $response->withBody($body);
        $this->assertOutputConflict(fn() => $response->setIsChunk(true));
        $this->assertOutputConflict(fn() => $response->sendFile('ignored'));
        $this->assertTrue($response->__response());
        $this->assertSame(['payload'], $native->endedContents);
    }

    public function testSubmissionWithoutBufferedContentSkipsStreamCreation(): void
    {
        foreach (['empty', 'file', 'chunk'] as $mode) {
            $response = new class(new FakeSwooleResponse()) extends Response {
                protected function createBody(): Stream
                {
                    throw new \LogicException('Unexpected response body allocation');
                }
            };
            if ($mode === 'file') {
                $response->sendFile('file');
            } elseif ($mode === 'chunk') {
                $response->setIsChunk(true);
                $response->write('data');
            }
            $this->assertTrue($response->__response());
        }
    }

    public function testHeaderFailureStopsOutputAndIsNotRetried(): void
    {
        foreach (['status', 'header', 'cookie'] as $operation) {
            $native = new FakeSwooleResponse();
            $native->fail = $operation;
            $response = new Response($native);
            $response->setCookie('test');
            $response->setIsChunk(true);
            $this->assertFalse($response->write('data'));
            $this->assertFalse($response->__response());
            $this->assertSame([], $native->writtenContents);
            $this->assertSame(1, array_count_values($native->calls)[$operation]);
        }
    }

    public function testBufferedWritesRequireAllBytesToBeWritten(): void
    {
        $response = new Response();
        $this->assertTrue($response->write(''));
        $response->withBody(new class extends Stream {
            public function write(string $string): int
            {
                return 1;
            }
        });
        $this->assertFalse($response->write('abc'));
    }

    public function testDestroyingUnusedResponseDoesNotCreateBody(): void
    {
        $response = new class extends Response {
            public static int $allocations = 0;

            protected function createBody(): Stream
            {
                self::$allocations++;
                return parent::createBody();
            }
        };
        $class = $response::class;
        unset($response);
        $this->assertSame(0, $class::$allocations);
    }

    public function testBufferedResponseIsTransferredToSwooleResponse(): void
    {
        $swooleResponse = new FakeSwooleResponse();
        $response = new Response($swooleResponse);
        $response->withStatus(201)->withHeader('X-Test', 'yes');
        $response->setCookie('session', 'abc');
        $response->write('body');

        $this->assertTrue($response->__response());
        $this->assertSame(201, $swooleResponse->statusCode);
        $this->assertContains(['X-Test', 'yes'], $swooleResponse->headers);
        $this->assertContains(['Server', 'EasySwoole'], $swooleResponse->headers);
        $this->assertSame('session', $swooleResponse->cookies[0][0]);
        $this->assertSame('abc', $swooleResponse->cookies[0][1]);
        $this->assertSame(['body'], $swooleResponse->endedContents);
    }

    public function testLogicalEndPreventsFurtherWritesButCanStillBeSubmitted(): void
    {
        $swooleResponse = new FakeSwooleResponse();
        $response = new Response($swooleResponse);
        $response->write('before');
        $response->end();

        $this->assertSame(Response::STATUS_LOGICAL_END, $response->isEndResponse());
        $this->assertFalse($response->write('after'));
        $this->assertTrue($response->__response());
        $this->assertSame(['before'], $swooleResponse->endedContents);
    }

    public function testChunkWritesAreSentImmediately(): void
    {
        $swooleResponse = new FakeSwooleResponse();
        $response = new Response($swooleResponse);
        $response->setIsChunk(true);

        $this->assertTrue($response->write('chunk'));
        $this->assertSame(['chunk'], $swooleResponse->writtenContents);
        $this->assertSame('', (string) $response->getBody());
    }

    public function testSendFileUsesSwooleSendFileInsteadOfEnd(): void
    {
        $swooleResponse = new FakeSwooleResponse();
        $response = new Response($swooleResponse);
        $response->sendFile('/tmp/download.txt');

        $this->assertTrue($response->__response());
        $this->assertSame(['/tmp/download.txt'], $swooleResponse->sentFiles);
        $this->assertSame(0, $swooleResponse->endCalls);
    }

    public function testChunkHeadersAreAppliedOnceBeforeFirstWrite(): void
    {
        $swooleResponse = new FakeSwooleResponse();
        $response = new Response($swooleResponse);
        $response->setIsChunk(true);
        $response->withStatus(201)->withHeader('X-Test', 'yes');
        $response->setCookie('session', 'abc');
        $response->write('one');
        $response->write('two');
        $response->__response();

        $this->assertSame(['status', 'header', 'header', 'cookie', 'write', 'write', 'end'], $swooleResponse->calls);
        $this->assertSame(201, $swooleResponse->statusCode);
        $this->assertContains(['X-Test', 'yes'], $swooleResponse->headers);
        $this->assertSame('session', $swooleResponse->cookies[0][0]);
    }

    public function testRedirectSetsStatusAndLocation(): void
    {
        $response = new Response();

        $this->assertTrue($response->redirect('/next', 301));
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame(['/next'], $response->getHeader('Location'));
    }
}

class FakeSwooleResponse extends \Swoole\Http\Response
{
    public int $statusCode = 0;
    public array $headers = [];
    public array $cookies = [];
    public array $endedContents = [];
    public array $writtenContents = [];
    public array $sentFiles = [];
    public int $endCalls = 0;
    public array $calls = [];
    public string $fail = '';

    public function __construct()
    {
    }

    public function status(int $http_code, string $reason = ''): bool
    {
        $this->statusCode = $http_code;
        $this->calls[] = 'status';
        return $this->fail !== 'status';
    }

    public function header(string $key, array|string $value, bool $format = true): bool
    {
        $this->headers[] = [$key, $value];
        $this->calls[] = 'header';
        return $this->fail !== 'header';
    }

    public function cookie(
        \Swoole\Http\Cookie|string $name_or_object,
        string $value = '',
        int $expires = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httponly = false,
        string $samesite = '',
        string $priority = '',
        bool $partitioned = false
    ): bool {
        $this->cookies[] = func_get_args();
        $this->calls[] = 'cookie';
        return $this->fail !== 'cookie';
    }

    public function end(?string $content = null): bool
    {
        $this->endCalls++;
        $this->calls[] = 'end';
        $this->endedContents[] = $content;
        return $this->fail !== 'end';
    }

    public function write(string $content): bool
    {
        $this->writtenContents[] = $content;
        $this->calls[] = 'write';
        return $this->fail !== 'write';
    }

    public function sendfile(string $filename, int $offset = 0, int $length = 0): bool
    {
        $this->sentFiles[] = $filename;
        $this->calls[] = 'sendfile';
        return $this->fail !== 'sendfile';
    }

    public function detach(): bool
    {
        return $this->fail !== 'detach';
    }
}
