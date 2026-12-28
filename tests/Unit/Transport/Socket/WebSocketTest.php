<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Socket;

use Crustum\AiInteraction\Transport\Socket\WebSocket;
use PHPUnit\Framework\TestCase;

/**
 * WebSocket frame codec coverage.
 *
 * Ported from Panifex Pest tests; pure encode/decode, no socket needed.
 */
final class WebSocketTest extends TestCase
{
    public function testRoundTripsMaskedClientFrame(): void
    {
        $frame = WebSocket::encode('{"envelope_id":"abc"}', WebSocket::TEXT, "\x01\x02\x03\x04");

        self::assertSame(0x80, ord($frame[1]) & 0x80);
        self::assertStringNotContainsString('envelope_id', $frame);

        $decoded = WebSocket::decode($frame);

        self::assertNotNull($decoded);
        self::assertSame('{"envelope_id":"abc"}', $decoded['payload']);
        self::assertSame(WebSocket::TEXT, $decoded['opcode']);
        self::assertTrue($decoded['fin']);
        self::assertSame(strlen($frame), $decoded['consumed']);
    }

    public function testDecodesUnmaskedServerFrame(): void
    {
        $frame = WebSocket::encode('{"type":"hello"}');

        self::assertSame(0, ord($frame[1]) & 0x80);
        self::assertSame('{"type":"hello"}', WebSocket::decode($frame)['payload']);
    }

    public function testUses16BitAnd64BitLengthForms(): void
    {
        $medium = str_repeat('a', 300);
        $large = str_repeat('b', 70000);

        self::assertSame(126, ord(WebSocket::encode($medium)[1]) & 0x7F);
        self::assertSame($medium, WebSocket::decode(WebSocket::encode($medium))['payload']);
        self::assertSame(127, ord(WebSocket::encode($large)[1]) & 0x7F);
        self::assertSame($large, WebSocket::decode(WebSocket::encode($large))['payload']);
    }

    public function testWaitsForRestOfIncompleteFrame(): void
    {
        $frame = WebSocket::encode('a complete message');

        self::assertNull(WebSocket::decode(substr($frame, 0, 1)));
        self::assertNull(WebSocket::decode(substr($frame, 0, 8)));
        self::assertSame(strlen($frame), WebSocket::decode($frame . 'extra')['consumed']);
    }

    public function testReadsPingAndCloseOpcodes(): void
    {
        self::assertSame(WebSocket::PING, WebSocket::decode(WebSocket::encode('', WebSocket::PING))['opcode']);
        self::assertSame(WebSocket::CLOSE, WebSocket::decode(WebSocket::encode(pack('n', 1000), WebSocket::CLOSE))['opcode']);
    }

    public function testComputesHandshakeAcceptKey(): void
    {
        self::assertSame('s3pPLMBiTxaQ9kYGzzhZRbK+xOo=', WebSocket::acceptKey('dGhlIHNhbXBsZSBub25jZQ=='));
    }
}
