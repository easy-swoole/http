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
        foreach (['end', 'sendfile'] as $operation) {
            $native = new FakeSwooleResponse();
            $native->fail = $operation;
            $response = new Response($native);
            if ($operation === 'sendfile') {
                $response->sendFile(__FILE__);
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
        $response->enableChunk();
        $controller = new class(new Request(), $response, 'denied') extends Controller {
            public function denied(): bool
            {
                return $this->writeJson(401, null, 'denied');
            }
        };

        $this->assertFalse($controller->denied());
        $this->assertSame(401, $native->statusCode);
        $this->assertContains(['Content-Type', 'application/json;charset=utf-8'], $native->headers);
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
        $this->assertOutputConflict(fn() => $response->enableChunk());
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
        $response->sendFile(__FILE__);
        $this->assertOutputConflict(fn () => $response->sendFile(__FILE__));
        $this->assertOutputConflict(fn() => $response->sendFile('second'));
        $this->assertOutputConflict(fn() => $response->enableChunk());
        $this->assertOutputConflict(fn() => $response->write('ignored'));
        $this->assertTrue($response->redirect('/late'));
        $this->assertSame(__FILE__, $response->getSendFile());
        $this->assertOutputConflict(fn() => $response->withBody(new Stream('data')));
        $this->assertTrue($response->__response());
        $this->assertSame([__FILE__], $native->sentFiles);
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
        $this->assertOutputConflict(fn() => $response->sendFile(__FILE__));
        $this->assertOutputConflict(fn() => $response->enableChunk());
        $this->assertTrue($response->__response());
    }

    public function testChunkModeIsPermanentButEmptyWritesDoNotCommitHeaders(): void
    {
        $native = new FakeSwooleResponse();
        $response = new Response($native);
        $response->getBody();
        $response->write('');
        $response->enableChunk();
        $response->enableChunk();
        $this->assertOutputConflict(fn() => $response->withBody(new Stream()));
        $this->assertOutputConflict(fn() => $response->sendFile('ignored'));
        $this->assertTrue($response->write(''));
        $this->assertSame([], $native->calls);
        $response->withStatus(201);
        $this->assertTrue($response->setCookie('first', 'yes'));
        $this->assertTrue($response->write('0'));
        $this->assertOutputConflict(fn() => $response->withBody(new Stream()));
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
        $this->assertOutputConflict(fn() => $response->enableChunk());
        $this->assertOutputConflict(fn() => $response->sendFile('ignored'));
        $this->assertTrue($response->__response());
        $this->assertSame(['existing'], $native->endedContents);

        $native = new FakeSwooleResponse();
        $response = new Response($native);
        $body = $response->getBody();
        $response->enableChunk();
        $response->write('first');
        $body->write('unexpected');
        $this->assertTrue($response->write('second'));
        $this->assertOutputConflict(fn () => $response->withBody(new Stream()));
        $this->assertTrue($response->__response());
        $this->assertSame(['first', 'second'], $native->writtenContents);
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
        $this->assertOutputConflict(fn() => $response->enableChunk());
        $this->assertOutputConflict(fn() => $response->sendFile('ignored'));
        $this->assertTrue($response->__response());
        $this->assertSame(['payload'], $native->endedContents);
    }

    public function testSubmissionWithoutBufferedContentSkipsStreamCreation(): void
    {
        $getInitializedBody = new \ReflectionMethod(Response::class, 'getInitializedBody');
        foreach (['empty', 'file', 'chunk'] as $mode) {
            $response = new Response(new FakeSwooleResponse());
            if ($mode === 'file') {
                $response->sendFile(__FILE__);
            } elseif ($mode === 'chunk') {
                $response->enableChunk();
                $response->write('data');
            }
            $this->assertNull($getInitializedBody->invoke($response), $mode);
            $this->assertTrue($response->__response());
            $this->assertNull($getInitializedBody->invoke($response), $mode);
        }
    }

    public function testHeaderFailureStopsOutputAndIsNotRetried(): void
    {
        foreach (['status', 'header'] as $operation) {
            $native = new FakeSwooleResponse();
            $native->fail = $operation;
            $response = new Response($native);
            $response->setCookie('test');
            $response->enableChunk();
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
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Incomplete response write');
        $response->write('abc');
    }

    public function testLazyBufferTransfersOnceWithCursorAtEnd(): void
    {
        $response = new Response($native = new FakeSwooleResponse());
        $prefix = "字\0";
        $response->write($prefix);
        $response->write('0');
        $getBody = new \ReflectionMethod(Response::class, 'getInitializedBody');
        $this->assertNull($getBody->invoke($response));
        $body = $response->getBody();
        $this->assertSame(strlen($prefix . '0'), $body->tell());
        $this->assertSame($body, $response->getBody());
        $response->write('c');
        $this->assertTrue($response->__response());
        $this->assertSame([$prefix . '0c'], $native->endedContents);
        unset($response);
        $this->assertSame($prefix . '0c', (string) $body);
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
        $this->assertContains(['Set-Cookie', 'session=abc; path=/'], $swooleResponse->headers);
        $this->assertSame([], $swooleResponse->cookies);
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
        $response->enableChunk();

        $this->assertTrue($response->write('chunk'));
        $this->assertSame(['chunk'], $swooleResponse->writtenContents);
        $this->assertSame('', (string) $response->getBody());
    }

    public function testSendFileUsesSwooleSendFileInsteadOfEnd(): void
    {
        $swooleResponse = new FakeSwooleResponse();
        $response = new Response($swooleResponse);
        $response->sendFile(__FILE__);

        $this->assertTrue($response->__response());
        $this->assertSame([__FILE__], $swooleResponse->sentFiles);
        $this->assertSame(0, $swooleResponse->endCalls);
    }

    public function testChunkHeadersAreAppliedOnceBeforeFirstWrite(): void
    {
        $swooleResponse = new FakeSwooleResponse();
        $response = new Response($swooleResponse);
        $response->enableChunk();
        $response->withStatus(201)->withHeader('X-Test', 'yes');
        $response->setCookie('session', 'abc');
        $response->write('one');
        $response->write('two');
        $response->__response();

        $this->assertSame(['status', 'header', 'header', 'header', 'write', 'write', 'end'], $swooleResponse->calls);
        $this->assertSame(201, $swooleResponse->statusCode);
        $this->assertContains(['X-Test', 'yes'], $swooleResponse->headers);
        $this->assertContains(['Set-Cookie', 'session=abc; path=/'], $swooleResponse->headers);
    }

    public function testCookiesAndMultivalueHeadersShareOneSubmissionPath(): void
    {
        $response = new Response($native = new FakeSwooleResponse());
        $response->withStatus(202, 'Queued')->withHeader('set-cookie', 'a=1');
        $this->assertTrue($response->setCookie('b', 'a b+c', secure: true, httponly: true, samesite: 'Lax'));
        $response->setCookie('c', '0');
        $response->setCookie('d');
        $values = $response->getHeader('Set-Cookie');
        $this->assertSame('a=1', $values[0]);
        $this->assertSame('b=a+b%2Bc; path=/; secure; HttpOnly; SameSite=Lax', $values[1]);
        $this->assertSame('c=0; path=/', $values[2]);
        $this->assertStringStartsWith('d=deleted;', $values[3]);
        $response->withHeader('123', ['0', '']);
        $audit = \EasySwoole\Http\Utility::toString($response, false);
        $this->assertSame(4, substr_count($audit, "\r\nset-cookie: "));
        $this->assertTrue($response->__response());
        $this->assertSame('Queued', $native->reason);
        $this->assertSame([
            ['Server', 'EasySwoole'], ['set-cookie', $values], ['123', ['0', '']],
        ], $native->headers);
    }

    public function testWriteFailureDoesNotRetryHeadersOrPreventEnd(): void
    {
        $response = new Response($native = new FakeSwooleResponse());
        $response->enableChunk();
        $native->fail = 'write';
        $this->assertFalse($response->write('first'));
        $this->assertNull($response->detach());
        $this->assertFalse($response->setCookie('late'));
        $native->fail = '';
        $response->enableChunk();
        $this->assertTrue($response->write('second'));
        $this->assertTrue($response->__response());
        $this->assertSame(['status', 'header', 'write', 'write', 'end'], $native->calls);
    }

    public function testNumericStatusUsesOneIntegerForPhraseAndSubmission(): void
    {
        $response = new Response($native = new FakeSwooleResponse());
        $response->withStatus('0204')->write('ignored');
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('No Content', $response->getReasonPhrase());
        $this->assertTrue($response->__response());
        $this->assertSame(204, $native->statusCode);
        $this->assertSame('No Content', $native->reason);
        $this->assertSame([null], $native->endedContents);
    }

    public function testNoBodyStatusesSkipReadAndSendFileAndRejectFirstChunk(): void
    {
        foreach ([204, 205, 304] as $status) {
            foreach (['file', 'buffer', 'chunk'] as $mode) {
                $response = new Response($native = new FakeSwooleResponse());
                $response->withStatus($status)->withHeader('Content-Length', '7');
                if ($mode === 'file') {
                    $response->sendFile(__FILE__);
                } elseif ($mode === 'buffer') {
                    $body = $this->createMock(\Psr\Http\Message\StreamInterface::class);
                    $body->expects($this->never())->method('__toString');
                    $response->withBody($body);
                } else {
                    $response->enableChunk();
                    $this->assertTrue($response->write(''));
                    $this->assertOutputConflict(fn () => $response->write('0'));
                    $this->assertSame([], $native->calls);
                }
                $this->assertTrue($response->__response());
                $this->assertSame(['status', 'header', 'header', 'end'], $native->calls);
                $this->assertSame([null], $native->endedContents);
            }
        }
    }

    public function testPreparationFailureConsumesSubmissionBeforeHeaders(): void
    {
        $response = new Response($native = new FakeSwooleResponse());
        $body = $this->createMock(\Psr\Http\Message\StreamInterface::class);
        $body->method('__toString')->willThrowException(new \RuntimeException('body'));
        $response->withBody($body);
        try {
            $response->__response();
            $this->fail('Should fail to prepare body');
        } catch (\RuntimeException $error) {
            $this->assertSame('body', $error->getMessage());
        }
        $this->assertFalse($response->__response());
        $this->assertSame([], $native->calls);
    }

    public function testNoNativeDoesNotConsumeSubmissionOrReadBody(): void
    {
        $response = new Response();
        $body = $this->createMock(\Psr\Http\Message\StreamInterface::class);
        $body->expects($this->never())->method('__toString');
        $response->withBody($body);
        $this->assertOutputConflict(fn () => $response->__response());
        $this->assertOutputConflict(fn () => $response->detach());
        $this->assertSame(Response::STATUS_NOT_END, $response->isEndResponse());
    }

    public function testInvalidFileSelectionCanBeCorrected(): void
    {
        $response = new Response();
        try {
            $response->sendFile(__DIR__);
            $this->fail('Directories cannot be sent');
        } catch (\RuntimeException) {
            $this->assertNull($response->getSendFile());
        }
        $response->sendFile(__FILE__);
        $this->assertOutputConflict(fn () => $response->write(''));
        $this->assertSame(__FILE__, $response->getSendFile());
    }

    public function testEndedResponseCannotDetachOrChangeBody(): void
    {
        $response = new Response($native = new FakeSwooleResponse());
        $native->fd = 42;
        $response->write('original');
        $response->end();
        $this->assertNull($response->detach());
        $this->assertOutputConflict(fn () => $response->withBody(new Stream('changed')));
        $this->assertTrue($response->__response());
        $this->assertSame(['original'], $native->endedContents);
    }

    public function testCreateFromFdReportsNativeFailureOutsideServer(): void
    {
        $this->expectException(\RuntimeException::class);
        Response::createFromFd(0);
    }

    public function testReadonlyBodyCanBeReplacedAfterWriteFailure(): void
    {
        $response = new Response($native = new FakeSwooleResponse());
        $response->write('old');
        $response->withBody(new \EasySwoole\Http\Message\StringStream('partial'));
        try {
            $response->write('!');
            $this->fail('Expected read-only stream');
        } catch (\RuntimeException) {
            $this->assertSame(Response::STATUS_NOT_END, $response->isEndResponse());
        }
        $response->withBody(new \EasySwoole\Http\Message\StringStream('final'));
        $this->assertTrue($response->__response());
        $this->assertSame(['final'], $native->endedContents);
    }

    public function testChunkMetadataExceptionEndsSubmission(): void
    {
        $native = new class extends FakeSwooleResponse {
            public function header(string $key, array|string $value, bool $format = true): bool
            {
                throw new \RuntimeException('header');
            }
        };
        $response = new Response($native);
        $response->enableChunk();
        try {
            $response->write('first');
            $this->fail('Header exception swallowed');
        } catch (\RuntimeException $error) {
            $this->assertSame('header', $error->getMessage());
        }
        $this->assertSame(Response::STATUS_REAL_END, $response->isEndResponse());
        $this->assertFalse($response->__response());
        $this->assertSame(['status'], $native->calls);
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
    public string $reason = '';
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
        $this->reason = $reason;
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
