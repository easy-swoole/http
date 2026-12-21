<?php

namespace EasySwoole\Http\Tests;

use EasySwoole\Http\Message\Response;
use PHPUnit\Framework\TestCase;

class MessageResponseTest extends TestCase
{
    public function testCanUpdateReasonPhraseWithoutChangingStatusCode(): void
    {
        $response = new Response();

        $response->withStatus(200, 'Custom');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('Custom', $response->getReasonPhrase());
    }

    public function testCanRestoreDefaultReasonPhraseWithoutChangingStatusCode(): void
    {
        $response = new Response();
        $response->withStatus(200, 'Custom');

        $response->withStatus(200);

        $this->assertSame('OK', $response->getReasonPhrase());
    }

    public function testChangingStatusUsesDefaultReasonPhrase(): void
    {
        $response = new Response();
        $response->withStatus(404);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Not Found', $response->getReasonPhrase());
    }

    public function testExplicitZeroAndUnknownStatusPhrase(): void
    {
        $response = new Response();
        $this->assertSame('0', $response->withStatus(200, '0')->getReasonPhrase());
        $this->assertSame('', $response->withStatus(599)->getReasonPhrase());
        $this->assertFalse($response->hasHeader('Server'));
    }

    public function testNonNumericStatusCannotReplaceTheCurrentStatus(): void
    {
        $response = (new Response())->withStatus(202, 'Queued');
        try {
            $response->withStatus('wrong');
            $this->fail('Expected a type error');
        } catch (\TypeError) {
            $this->assertSame(202, $response->getStatusCode());
            $this->assertSame('Queued', $response->getReasonPhrase());
        }
    }
}
