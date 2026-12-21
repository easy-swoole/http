<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\UrlParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UrlParserTest extends TestCase
{
    #[DataProvider('pathProvider')]
    public function testPathInfo(string $input, string $expected): void
    {
        $this->assertSame($expected, UrlParser::pathInfo($input));
    }

    public static function pathProvider(): array
    {
        return [
            'empty path' => ['', '/'],
            'root path' => ['/', '/'],
            'root index' => ['/index.php', '/'],
            'nested index' => ['/api/index.php', '/api'],
            'extension removed' => ['/api/user.html', '/api/user'],
            'plain path' => ['/api/user', '/api/user'],
            'root dotfile' => ['/.env', '/.env'],
            'nested dotfile' => ['/user/.git', '/user/.git'],
            'dotfile with extensions' => ['/download/.archive.tar.gz', '/download/.archive.tar.gz'],
            'dotfile with trailing slash' => ['/user/.env/', '/user/.env/'],
            'single dot' => ['/user/.', '/user/.'],
            'double dot' => ['/user/..', '/user/..'],
            'only the final segment matters' => ['/.well-known/app.json', '/.well-known/app'],
            'only the last extension is removed' => ['/a/b.v1.html', '/a/b.v1'],
            'trailing dot' => ['/file.', '/file'],
            'zero filename' => ['/user/0.html', '/user/0'],
        ];
    }

    public function testAppendQueryAddsAndOverridesArguments(): void
    {
        $url = UrlParser::appendQuery('https://example.com/path?a=old&keep=yes', [
            'a' => 'new',
            'page' => 2,
        ]);

        $this->assertSame('https://example.com/path?a=new&page=2&keep=yes', $url);
    }

    public function testAppendQueryIgnoresHtmlOutputSeparator(): void
    {
        $previous = ini_set('arg_separator.output', '&amp;');
        $this->assertNotFalse($previous);
        try {
            $this->assertSame('/items?b=2&a=1', UrlParser::appendQuery('/items?a=1', ['b' => 2]));
        } finally {
            ini_set('arg_separator.output', $previous);
        }
    }
}
