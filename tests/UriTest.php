<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\Message\Uri;
use PHPUnit\Framework\TestCase;

class UriTest extends TestCase
{
    public function testParsesAndRebuildsCompleteUri(): void
    {
        $uri = new Uri('https://user:pass@example.com:8443/a/b?x=1#section');

        $this->assertSame('https', $uri->getScheme());
        $this->assertSame('user:pass', $uri->getUserInfo());
        $this->assertSame('example.com', $uri->getHost());
        $this->assertSame(8443, $uri->getPort());
        $this->assertSame('/a/b', $uri->getPath());
        $this->assertSame('x=1', $uri->getQuery());
        $this->assertSame('section', $uri->getFragment());
        $this->assertSame('user:pass@example.com:8443', $uri->getAuthority());
        $this->assertSame('https://user:pass@example.com:8443/a/b?x=1#section', (string) $uri);
    }

    public function testComponentsCanBeBuiltIndividually(): void
    {
        $uri = new Uri();
        $uri->withScheme('HTTP')
            ->withUserInfo('user', 'secret')
            ->withHost('EXAMPLE.COM')
            ->withPort(8080)
            ->withPath('/resource')
            ->withQuery('page=2')
            ->withFragment('top');

        $this->assertSame('example.com', $uri->getHost());
        $this->assertSame('http', $uri->getScheme());
        $this->assertSame('http://user:secret@example.com:8080/resource?page=2#top', (string) $uri);
    }

    public function testEmptyHostOmitsAuthorityWithoutDiscardingOtherComponents(): void
    {
        $uri = (new Uri('/path'))->withPort(80);
        $this->assertSame('', $uri->getAuthority());
        $this->assertSame('/path', (string) $uri);
        $uri->withUserInfo('user', 'pass')->withHost('example.com')->withHost('');
        $this->assertSame('', $uri->getAuthority());
        $this->assertSame('/path', (string) $uri);
        $uri->withHost('0');
        $this->assertSame('user:pass@0:80', $uri->getAuthority());
    }

    public function testEmptyUserClearsCredentialsEvenWithAPassword(): void
    {
        $uri = new Uri('https://user:pass@example.com/path');
        $uri->withUserInfo('', 'secret');
        $this->assertSame('', $uri->getUserInfo());
        $this->assertSame('https://example.com/path', (string) $uri);
        $uri->withUserInfo('0', '0');
        $this->assertSame('0:0@example.com', $uri->getAuthority());
        $uri->withUserInfo('');
        $this->assertSame('example.com', $uri->getAuthority());
    }

    public function testParsedUserInfoMatchesExplicitCredentials(): void
    {
        foreach ([
            [':pass', '', 'pass', ''],
            ['0:0', '0', '0', '0:0'],
            ['user', 'user', null, 'user'],
            ['user:', 'user', '', 'user:'],
        ] as [$input, $user, $password, $expected]) {
            $parsed = new Uri("https://{$input}@example.com/path");
            $built = (new Uri('https://example.com/path'))->withUserInfo($user, $password);
            $this->assertSame($expected, $parsed->getUserInfo());
            $this->assertSame((string) $built, (string) $parsed);
        }
    }

    public function testHttpsSchemeMatchesConstructorAfterNormalization(): void
    {
        $uri = (new Uri('//example.com/report'))->withScheme('HtTpS');
        $this->assertSame('https', $uri->getScheme());
        $this->assertSame('https://example.com/report', (string) $uri);
        $this->assertSame((string) new Uri('HTTPS://example.com/report'), (string) $uri);
    }

    public function testRelativeUriUsesExpectedDefaults(): void
    {
        $uri = new Uri('/path/to/resource?enabled=1');

        $this->assertSame('', $uri->getScheme());
        $this->assertSame('', $uri->getHost());
        $this->assertSame('/path/to/resource', $uri->getPath());
        $this->assertSame('/path/to/resource?enabled=1', (string) $uri);
    }

    public function testUriSerializationOnlyNormalizesLocalPath(): void
    {
        foreach (['', '?page=2', '#tab', '//cdn.example/a', 'http://0@example.com:0'] as $url) {
            $this->assertSame($url, (string) new Uri($url));
        }
        $uri = (new Uri())->withPath('//name');
        $this->assertSame('/name', (string) $uri);
        $this->assertSame('//name', $uri->getPath());
        $uri->withPath('reports/p1')->withHost('example.com')->withScheme('https');
        $this->assertSame('https://example.com/reports/p1', (string) $uri);
        $this->assertSame('reports/p1', $uri->getPath());
    }
}
