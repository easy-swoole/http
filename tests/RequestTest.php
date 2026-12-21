<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\Request;
use EasySwoole\Http\Message\UploadFile;
use PHPUnit\Framework\TestCase;

class RequestTest extends TestCase
{
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->temporaryFiles = [];
    }

    public function testRawBodyFailureIsReportedOnAccess(): void
    {
        $source = new class extends FakeSwooleRequest {
            public function getContent(): string|false
            {
                return false;
            }
        };
        $source->fd = 1;
        $request = new Request($source);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to read request body');
        $request->getBody();
    }

    public function testRawBodyIsLoadedOnlyOnFirstAccess(): void
    {
        $source = new FakeSwooleRequest();
        $source->fd = 1;
        $request = new Request($source);
        $this->assertSame(0, $source->bodyReads);
        $body = $request->getBody();
        $this->assertSame('payload', (string) $body);
        $this->assertSame($body, $request->getBody());
        unset($request);
        $this->assertSame(1, $source->bodyReads);
    }

    public function testDestroyingUnreadRequestSkipsRawBody(): void
    {
        $source = new FakeSwooleRequest();
        $source->fd = 1;
        $request = new Request($source);
        $request->getParsedBody();
        $request->getUploadedFiles();
        unset($request);
        $this->assertSame(0, $source->bodyReads);
    }

    public function testNativeLowercaseHeadersArePreserved(): void
    {
        $swooleRequest = new FakeSwooleRequest();
        $swooleRequest->header = [
            'host' => 'example.com',
            'x-trace-id' => 'trace-123',
            'accept' => 'application/json',
        ];

        $request = new Request($swooleRequest);

        $this->assertSame([
            'host' => ['example.com'],
            'x-trace-id' => ['trace-123'],
            'accept' => ['application/json'],
        ], $request->getHeaders());
        $this->assertSame(['example.com'], $request->getHeader('host'));
        $this->assertSame('trace-123', $request->getHeaderLine('x-trace-id'));
        $this->assertSame(['application/json'], $request->getHeader('accept'));
    }

    public function testHeadersWithDifferentCasingAreMergedAfterNormalization(): void
    {
        $swooleRequest = new FakeSwooleRequest();
        $swooleRequest->header = [
            'X-Test' => 'first',
            'x-test' => 'second',
        ];

        $request = new Request($swooleRequest);

        $this->assertSame(['first', 'second'], $request->getHeader('x-test'));
        $this->assertCount(1, $request->getHeaders());
    }

    public function testUriParsesHostAndPortWithoutSplittingIpv6Address(): void
    {
        $source = new FakeSwooleRequest();
        foreach ([
            ['[::1]:8080', '[::1]', 8080],
            ['[2001:db8::1]', '[2001:db8::1]', null],
            ['Example.com:8080', 'example.com', 8080],
            ['example.com', 'example.com', null],
            ['example.com:', 'example.com', null],
            ['example.com:65535', 'example.com', 65535],
            ['example.com:65536', 'example.com', null],
            ['[::1]:abc', '[::1]', null],
            ['[::1]:', '[::1]', null],
            ['::1', '::1', null],
            ['example.com:0', 'example.com', 0],
            ['0:80', '0', 80],
            ['', '', null],
        ] as [$header, $host, $port]) {
            $source->header = ['host' => $header];
            $uri = (new Request($source))->getUri();
            $this->assertSame($host, $uri->getHost());
            $this->assertSame($port, $uri->getPort());
        }
        $source->header = [];
        $uri = (new Request($source))->getUri();
        $this->assertSame('', $uri->getHost());
        $this->assertSame('', $uri->getScheme());
        $this->assertNull($uri->getPort());
    }

    public function testEmptyParsedHostKeepsRelativeUriAndOriginalHeader(): void
    {
        $source = new FakeSwooleRequest();
        $source->server['path_info'] = '/items';
        $source->server['query_string'] = 'q=1';
        foreach ([':8080', ':', ':abc'] as $header) {
            $source->header = ['host' => $header];
            $request = new Request($source);
            $uri = $request->getUri();
            $this->assertSame('', $uri->getScheme());
            $this->assertSame('', $uri->getHost());
            $this->assertNull($uri->getPort());
            $this->assertSame('/items?q=1', (string) $uri);
            $this->assertSame('/items?q=1', $request->getRequestTarget());
            $this->assertSame($header, $request->getHeaderLine('Host'));
        }
    }

    public function testMissingSwooleHeadersProduceEmptyHeaderCollection(): void
    {
        $swooleRequest = new FakeSwooleRequest();
        $swooleRequest->header = null;

        $request = new Request($swooleRequest);

        $this->assertSame([], $request->getHeaders());
        $this->assertSame([], $request->getHeader('missing'));
        $this->assertSame('', $request->getHeaderLine('missing'));
    }

    public function testObjectBodyIsKeptIntact(): void
    {
        $body = (object) ['value' => 1];
        $this->assertSame($body, (new Request())->withParsedBody($body)->getParsedBody());
    }

    public function testUploadMetadataKeepsUnknownSizeDistinctFromZero(): void
    {
        $source = new FakeSwooleRequest();
        $file = $this->uploadFixture('data', 'example.txt', 'text/plain');
        foreach ([[null, null], [4, 4], [0, 0]] as [$input, $expected]) {
            $file['size'] = $input;
            $source->files = ['file' => $file];
            $request = new Request($source);
            $this->assertSame($expected, $request->getUploadedFile('file')->getSize());
        }
    }

    public function testRequestParametersPreferParsedBodyOverQuery(): void
    {
        $request = new Request();
        $request->withParsedBody(['same' => 'body', 'body' => true]);
        $request->withQueryParams(['same' => 'query', 'query' => true]);

        $this->assertSame([
            'same' => 'body',
            'body' => true,
            'query' => true,
        ], $request->getRequestParam());
        $this->assertSame('body', $request->getRequestParam('same'));
        $this->assertSame([
            'body' => true,
            'missing' => null,
        ], $request->getRequestParam('body', 'missing'));
    }

    public function testSingleUploadedFileIsNormalized(): void
    {
        $swooleRequest = new FakeSwooleRequest();
        $swooleRequest->files = [
            'avatar' => $this->uploadFixture('avatar-content', 'avatar.txt', 'text/plain'),
        ];

        $request = new Request($swooleRequest);
        $upload = $request->getUploadedFile('avatar');

        $this->assertInstanceOf(UploadFile::class, $upload);
        $this->assertSame(strlen('avatar-content'), $upload->getSize());
        $this->assertSame(UPLOAD_ERR_OK, $upload->getError());
        $this->assertSame('avatar.txt', $upload->getClientFilename());
        $this->assertSame('text/plain', $upload->getClientMediaType());
        $this->assertSame('avatar-content', (string) $upload->getStream());
    }

    public function testSelectedRequestParametersMatchFullMergeIncludingExplicitNull(): void
    {
        $request = new Request();
        $post = ['id' => null, 0 => false, 'amount' => 0, 'name' => ''];
        $query = ['id' => 7, 0 => true, 'amount' => 2, 'name' => 'a', 2 => 'query'];
        $request->withParsedBody($post)->withQueryParams($query);

        $this->assertSame($post + $query, $request->getRequestParam());
        $this->assertNull($request->getRequestParam('id'));
        $this->assertSame('query', $request->getRequestParam(key: 2));
        $this->assertSame(['id' => null], $request->getRequestParam('id', 'id'));
        $this->assertSame(
            [2 => 'query', 'name' => '', 0 => false, 'id' => null, 'amount' => 0, 'missing' => null],
            $request->getRequestParam(2, 'name', 0, 'id', 'amount', 'missing')
        );
        $request->withParsedBody(null);
        $this->assertSame(7, $request->getRequestParam('id'));
    }

    public function testMultipleUploadedFilesAreNormalized(): void
    {
        $swooleRequest = new FakeSwooleRequest();
        $swooleRequest->files = [
            'documents' => [
                $this->uploadFixture('first', 'first.txt', 'text/plain'),
                $this->uploadFixture('second', 'second.json', 'application/json'),
            ],
        ];

        $request = new Request($swooleRequest);
        $uploads = $request->getUploadedFile('documents');

        $this->assertCount(2, $uploads);
        $this->assertContainsOnlyInstancesOf(UploadFile::class, $uploads);
        $this->assertSame('first.txt', $uploads[0]->getClientFilename());
        $this->assertSame('second.json', $uploads[1]->getClientFilename());
    }

    public function testNativeMultipartProducesTheSameUploadTreeInBothModes(): void
    {
        $fields = [
            ['avatar', 'empty.txt', ''],
            ['docs[]', '', ''],
            ['docs[]', 'first.txt', 'a'],
            ['docs[]', 'second.txt', 'b'],
            ['orders[0][contract]', '', ''],
            ['orders[1][contract]', 'contract.txt', 'signed'],
            ['users[a][docs][2]', '', ''],
            ['users[a][docs][4]', 'notes.txt', 'notes'],
            ['x[name]', 'name.txt', 'n'],
            ['x[type]', 'type.txt', 't'],
            ['x[tmp_name]', 'temp.txt', 'p'],
            ['x[error]', 'error.txt', 'e'],
            ['x[size]', 'size.txt', 's'],
        ];
        $body = '';
        foreach ($fields as [$field, $name, $data]) {
            $body .= "--test\r\nContent-Disposition: form-data; name=\"$field\"; filename=\"$name\"\r\n"
                . "Content-Type: text/plain\r\n\r\n$data\r\n";
        }
        $body .= "--test--\r\n";
        $packet = "POST / HTTP/1.1\r\nHost: localhost\r\nContent-Type: multipart/form-data; boundary=test\r\n"
            . "Content-Length: " . strlen($body) . "\r\n\r\n" . $body;

        foreach ([false, true] as $parseFiles) {
            $native = \Swoole\Http\Request::create(['parse_files' => $parseFiles]);
            $native->parse($packet);
            $original = $native->files;
            $this->assertSame($parseFiles, isset($original['docs']['tmp_name']));
            $request = new Request($native);
            $files = $request->getUploadedFiles();
            $this->assertSame($original, $native->files);
            $this->assertSame(0, $files['avatar']->getSize());
            $this->assertSame([1, 2], array_keys($files['docs']));
            $this->assertSame('first.txt', $files['docs'][1]->getClientFilename());
            $this->assertSame('second.txt', $files['docs'][2]->getClientFilename());
            $this->assertSame([], $files['orders'][0]);
            $this->assertSame('contract.txt', $files['orders'][1]['contract']->getClientFilename());
            $this->assertSame([4], array_keys($files['users']['a']['docs']));
            $this->assertSame(['name', 'type', 'tmp_name', 'error', 'size'], array_keys($files['x']));
            $this->assertSame('temp.txt', $files['x']['tmp_name']->getClientFilename());
            $upload = $request->getUploadedFile('users')['a']['docs'][4];
            $this->assertSame(UPLOAD_ERR_OK, $upload->getError());
            $this->assertSame('text/plain', $upload->getClientMediaType());
            $this->assertSame('notes', (string) $upload->getStream());
            $target = tempnam(sys_get_temp_dir(), 'request-copy-');
            $this->temporaryFiles[] = $target;
            $upload->moveTo($target);
            $this->assertSame('notes', file_get_contents($target));
        }
    }

    public function testSeparateFileFieldsAreNormalizedIndependently(): void
    {
        $swooleRequest = new FakeSwooleRequest();
        $swooleRequest->files = [
            'file1' => $this->uploadFixture('file-one', 'file1.txt', 'text/plain'),
            'file2' => $this->uploadFixture('file-two', 'file2.json', 'application/json'),
        ];

        $request = new Request($swooleRequest);
        $file1 = $request->getUploadedFile('file1');
        $file2 = $request->getUploadedFile('file2');

        $this->assertInstanceOf(UploadFile::class, $file1);
        $this->assertInstanceOf(UploadFile::class, $file2);
        $this->assertSame('file1.txt', $file1->getClientFilename());
        $this->assertSame('file2.json', $file2->getClientFilename());
        $this->assertSame('text/plain', $file1->getClientMediaType());
        $this->assertSame('application/json', $file2->getClientMediaType());
        $this->assertSame('file-one', (string) $file1->getStream());
        $this->assertSame('file-two', (string) $file2->getStream());
        $this->assertSame(['file1', 'file2'], array_keys($request->getUploadedFiles()));
    }

    public function testEmptyTemporaryNamesAreSkipped(): void
    {
        $swooleRequest = new FakeSwooleRequest();
        $swooleRequest->files = [
            'single' => [
                'tmp_name' => '',
                'size' => 0,
                'error' => UPLOAD_ERR_NO_FILE,
                'name' => '',
                'type' => '',
            ],
            'documents' => [
                [
                    'tmp_name' => '',
                    'size' => 0,
                    'error' => UPLOAD_ERR_NO_FILE,
                    'name' => '',
                    'type' => '',
                ],
                $this->uploadFixture('valid', 'valid.txt', 'text/plain'),
            ],
        ];

        $request = new Request($swooleRequest);

        $this->assertNull($request->getUploadedFile('single'));
        $this->assertCount(1, $request->getUploadedFile('documents'));
        $this->assertSame('valid.txt', $request->getUploadedFile('documents')[1]->getClientFilename());
    }

    public function testUploadErrorStatusIsPreservedWhenTemporaryFileExists(): void
    {
        $swooleRequest = new FakeSwooleRequest();
        $file = $this->uploadFixture('partial', 'partial.txt', 'text/plain');
        $file['error'] = UPLOAD_ERR_PARTIAL;
        $swooleRequest->files = ['document' => $file];

        $request = new Request($swooleRequest);

        $this->assertSame(UPLOAD_ERR_PARTIAL, $request->getUploadedFile('document')->getError());
    }

    public function testMissingFilesCollectionProducesNoUploads(): void
    {
        $swooleRequest = new FakeSwooleRequest();
        $swooleRequest->files = null;

        $request = new Request($swooleRequest);

        $this->assertSame([], $request->getUploadedFiles());
        $this->assertNull($request->getUploadedFile('missing'));
    }

    public function testBodyIsBoundOnceAndFilesAreIndependentOfBody(): void
    {
        $source = new FakeSwooleRequest();
        $request = new Request($source);
        $source->files = ['photo' => ['error' => UPLOAD_ERR_PARTIAL, 'tmp_name' => '']];
        $file = $request->getUploadedFile('photo');
        $source->files = [];
        $this->assertSame($file, $request->getUploadedFiles()['photo']);
        $this->assertSame(UPLOAD_ERR_PARTIAL, $file->getError());
        $this->assertSame(0, $source->bodyReads);

        $body = new \EasySwoole\Http\Message\Stream('manual');
        $this->assertSame($request, $request->withBody($body)->withBody($body));
        $this->assertSame($body, $request->getBody());
        $this->assertSame(0, $source->bodyReads);
        $this->expectException(\LogicException::class);
        $request->withBody(new \EasySwoole\Http\Message\Stream());
    }

    public function testExplicitEmptyTreeAndFailedBodyReadCanBeRetriedIndependently(): void
    {
        $source = new class extends FakeSwooleRequest {
            public function getContent(): string|false
            {
                return ++$this->bodyReads === 1 ? false : '0';
            }
        };
        $source->files = ['x' => ['error' => UPLOAD_ERR_PARTIAL]];
        $request = new Request($source);
        $request->withUploadedFiles([]);
        $this->assertNull($request->getUploadedFile('x'));
        try {
            $request->getBody();
            $this->fail('Expected a failed read');
        } catch (\RuntimeException) {
            $this->assertSame(1, $source->bodyReads);
        }
        $this->assertSame('0', (string) $request->getBody());
        $this->assertFalse($request->getBody()->isWritable());
        $this->assertSame(2, $source->bodyReads);
    }

    public function testNativeRequestLifetimeIsIndependentOfUploadMetadata(): void
    {
        $body = "--boundary\r\nContent-Disposition: form-data; name=\"a\"; filename=\"a.txt\"\r\n"
            . "Content-Type: text/plain\r\n\r\nhello\r\n--boundary--\r\n";
        $native = \Swoole\Http\Request::create();
        $native->parse("POST /files HTTP/1.1\r\nHost: localhost\r\n"
            . "Content-Type: multipart/form-data; boundary=boundary\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
        $request = new Request($native);
        $upload = $request->getUploadedFile('a');
        $source = $upload->getTempName();
        $dest = tempnam(sys_get_temp_dir(), 'http-upload-');
        $this->temporaryFiles[] = $dest;
        $upload->moveTo($dest);
        $this->assertFileExists($source);
        unset($request, $native);
        clearstatcache(true, $source);
        $this->assertFileDoesNotExist($source);
        $this->assertSame('hello', file_get_contents($dest));
        $this->assertSame('a.txt', $upload->getClientFilename());
    }

    public function testNoArgumentRequestAndClosedBodyDoNotReinitialize(): void
    {
        $request = new Request();
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('', $request->getUri()->getPath());
        $this->assertSame('/', $request->getRequestTarget());
        $this->assertSame([], $request->getHeaders());
        $this->assertSame([], $request->getRequestParam());
        $this->assertSame([], $request->getUploadedFiles());
        $this->assertSame(0, $request->getBody()->getSize());

        $source = new FakeSwooleRequest();
        $request = new Request($source);
        $stream = $request->getBody();
        $stream->close();
        $this->assertSame($stream, $request->getBody());
        $this->assertSame('', (string) $request->getBody());
        $this->assertSame(1, $source->bodyReads);
        $this->expectException(\LogicException::class);
        $request->withBody(new \EasySwoole\Http\Message\Stream('new'));
    }

    private function uploadFixture(string $contents, string $name, string $type): array
    {
        $path = tempnam(sys_get_temp_dir(), 'request-upload-');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return [
            'tmp_name' => $path,
            'size' => strlen($contents),
            'error' => UPLOAD_ERR_OK,
            'name' => $name,
            'type' => $type,
        ];
    }
}

class FakeSwooleRequest extends \Swoole\Http\Request
{
    public int $bodyReads = 0;

    public function __construct()
    {
        $this->fd = 0;
        $this->server = [
            'server_protocol' => 'HTTP/1.1',
            'path_info' => '/',
            'request_method' => 'GET',
            'server_port' => 80,
        ];
    }

    public function getContent(): string|false
    {
        ++$this->bodyReads;
        return 'payload';
    }
}
