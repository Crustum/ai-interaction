<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Socket;

use Closure;
use RuntimeException;

/**
 * Just enough of RFC 6455 to hold a realtime connection open.
 *
 * A WebSocket library would be the package's only dependency, for a protocol
 * that fits on two screens: an HTTP upgrade, then frames with a two-byte
 * header. The framing is kept as static, pure functions — encode() and
 * decode() — so the part most likely to be wrong is the part covered by
 * tests, without a socket in sight.
 *
 * Reads are buffered and never block past their deadline, which is what lets
 * a transport wait "up to two seconds" from the session's idle hook and hand
 * control straight back when nothing arrives.
 */
class WebSocket
{
    /**
     * WebSocket handshake GUID from RFC 6455.
     */
    private const string GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    /**
     * Text frame opcode.
     */
    public const TEXT = 0x1;

    /**
     * Binary frame opcode.
     */
    public const BINARY = 0x2;

    /**
     * Close frame opcode.
     */
    public const CLOSE = 0x8;

    /**
     * Ping frame opcode.
     */
    public const PING = 0x9;

    /**
     * Pong frame opcode.
     */
    public const PONG = 0xA;

    /**
     * Connected socket stream.
     *
     * @var resource
     */
    private $stream;

    /**
     * Bytes read from the socket that do not yet form a complete frame.
     */
    private string $buffer;

    /**
     * Whether the connection is gone and the stream must not be touched.
     */
    private bool $closed = false;

    /**
     * Wrap a connected stream; use connect() to open one.
     *
     * @param resource $stream Connected socket stream.
     * @param string $buffered Bytes already read past the handshake response.
     */
    private function __construct($stream, string $buffered = '')
    {
        $this->stream = $stream;
        $this->buffer = $buffered;

        stream_set_blocking($this->stream, false);
    }

    /**
     * Open a connection to a ws:// or wss:// URL and complete the handshake.
     *
     * @param string $url WebSocket URL to connect to.
     * @param int $timeoutSeconds Handshake timeout in seconds.
     * @return self Connected socket.
     * @throws \RuntimeException When the URL is invalid or the handshake fails.
     */
    public static function connect(string $url, int $timeoutSeconds = 10): self
    {
        $parts = parse_url($url);

        if (!is_array($parts) || empty($parts['host'])) {
            throw new RuntimeException("Not a WebSocket URL: {$url}");
        }

        $secure = ($parts['scheme'] ?? 'wss') === 'wss';
        $host = $parts['host'];
        $port = (int)($parts['port'] ?? ($secure ? 443 : 80));
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        $stream = self::quietly(
            static function () use ($host, $port, $secure, $timeoutSeconds, &$errno, &$error): mixed {
                return stream_socket_client(
                    ($secure ? 'ssl' : 'tcp') . "://{$host}:{$port}",
                    $errno,
                    $error,
                    $timeoutSeconds,
                    STREAM_CLIENT_CONNECT,
                    stream_context_create(['ssl' => ['peer_name' => $host]]),
                );
            },
        );

        if (!is_resource($stream)) {
            throw new RuntimeException("Could not connect to {$host}: {$error}");
        }

        stream_set_timeout($stream, $timeoutSeconds);

        $key = base64_encode(random_bytes(16));

        fwrite($stream, implode("\r\n", [
            "GET {$path} HTTP/1.1",
            "Host: {$host}",
            'Upgrade: websocket',
            'Connection: Upgrade',
            "Sec-WebSocket-Key: {$key}",
            'Sec-WebSocket-Version: 13',
            '',
            '',
        ]));

        $response = '';

        while (!str_contains($response, "\r\n\r\n")) {
            $chunk = fread($stream, 8192);

            if ($chunk === false || $chunk === '') {
                fclose($stream);

                throw new RuntimeException("{$host} closed the connection during the WebSocket handshake.");
            }

            $response .= $chunk;
        }

        [$head, $rest] = explode("\r\n\r\n", $response, 2);

        if (!preg_match('#^HTTP/1\.1 101#', $head)) {
            fclose($stream);

            throw new RuntimeException("{$host} refused the WebSocket upgrade: " . strtok($head, "\r\n"));
        }

        if (!preg_match('/^Sec-WebSocket-Accept:\s*(\S+)/mi', $head, $match) || $match[1] !== self::acceptKey($key)) {
            fclose($stream);

            throw new RuntimeException("{$host} answered the WebSocket handshake with the wrong accept key.");
        }

        return new self($stream, $rest);
    }

    /**
     * Expected Sec-WebSocket-Accept value for a handshake key.
     *
     * @param string $key Client handshake key.
     * @return string Accept value the server must echo back.
     */
    public static function acceptKey(string $key): string
    {
        return base64_encode(sha1($key . self::GUID, true));
    }

    /**
     * Wait up to $timeout seconds for a complete text message.
     *
     * Pings are answered and fragments reassembled on the way. Null when the
     * deadline passes with nothing to show — that is not an error, it is the
     * normal state of an idle connection.
     *
     * @param float $timeout Seconds to wait for a complete message.
     * @return string|null Complete message, or null on an idle deadline.
     * @throws \RuntimeException When the connection is gone.
     */
    public function receive(float $timeout): ?string
    {
        $deadline = microtime(true) + $timeout;
        $message = '';

        while (true) {
            $frame = $this->readFrame($deadline);

            if ($frame === null) {
                return null;
            }

            [$fin, $opcode, $payload] = $frame;

            match ($opcode) {
                self::PING => $this->send($payload, self::PONG),
                self::CLOSE => $this->closedByPeer($payload),
                default => null,
            };

            if (in_array($opcode, [self::TEXT, self::BINARY, 0x0], true)) {
                $message .= $payload;

                if ($fin) {
                    return $message;
                }
            }
        }
    }

    /**
     * Send a masked client frame.
     *
     * @param string $payload Frame payload.
     * @param int $opcode Frame opcode.
     * @return void
     * @throws \RuntimeException When the connection is gone or the write fails.
     */
    public function send(string $payload, int $opcode = self::TEXT): void
    {
        $this->write(self::encode($payload, $opcode, random_bytes(4)));
    }

    /**
     * Say goodbye when the socket is still there, then close it.
     *
     * @return void
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        try {
            $this->write(self::encode('', self::CLOSE, random_bytes(4)));
        } catch (RuntimeException) {
            $this->swallowCloseFailure();
        }

        fclose($this->stream);
    }

    /**
     * Frame a payload.
     *
     * Client frames must be masked; server frames must not be, so a null mask
     * produces the server form — which is what the tests feed decode() to
     * stand in for the server.
     *
     * @param string $payload Frame payload.
     * @param int $opcode Frame opcode.
     * @param string|null $mask Masking key, or null for an unmasked server frame.
     * @return string Encoded frame bytes.
     */
    public static function encode(string $payload, int $opcode = self::TEXT, ?string $mask = null): string
    {
        $length = strlen($payload);
        $masked = $mask !== null ? 0x80 : 0x00;

        $frame = chr(0x80 | ($opcode & 0x0F) & 0xFF);

        if ($length < 126) {
            $frame .= chr(($masked | $length) & 0xFF);
        } elseif ($length < 65536) {
            $frame .= chr(($masked | 126) & 0xFF) . pack('n', $length);
        } else {
            $frame .= chr(($masked | 127) & 0xFF) . pack('J', $length);
        }

        if ($mask !== null) {
            $frame .= $mask . self::mask($payload, $mask);
        } else {
            $frame .= $payload;
        }

        return $frame;
    }

    /**
     * One frame off the front of a buffer, or null when the buffer does not yet hold a whole one.
     *
     * @param string $buffer Bytes to parse.
     * @return array{fin: bool, opcode: int, payload: string, consumed: int}|null Parsed frame, or null when incomplete.
     */
    public static function decode(string $buffer): ?array
    {
        if (strlen($buffer) < 2) {
            return null;
        }

        $first = ord($buffer[0]);
        $second = ord($buffer[1]);

        $fin = ($first & 0x80) !== 0;
        $opcode = $first & 0x0F;
        $masked = ($second & 0x80) !== 0;
        $length = $second & 0x7F;
        $offset = 2;

        if ($length === 126) {
            if (strlen($buffer) < 4) {
                return null;
            }

            $unpacked = unpack('n', substr($buffer, 2, 2));

            if ($unpacked === false) {
                return null;
            }

            $length = $unpacked[1];
            $offset = 4;
        } elseif ($length === 127) {
            if (strlen($buffer) < 10) {
                return null;
            }

            $unpacked = unpack('J', substr($buffer, 2, 8));

            if ($unpacked === false) {
                return null;
            }

            $length = $unpacked[1];
            $offset = 10;
        }

        $mask = null;

        if ($masked) {
            if (strlen($buffer) < $offset + 4) {
                return null;
            }

            $mask = substr($buffer, $offset, 4);
            $offset += 4;
        }

        if (strlen($buffer) < $offset + $length) {
            return null;
        }

        $payload = substr($buffer, $offset, $length);

        if ($mask !== null) {
            $payload = self::mask($payload, $mask);
        }

        return ['fin' => $fin, 'opcode' => $opcode, 'payload' => $payload, 'consumed' => $offset + $length];
    }

    /**
     * XOR a payload with its masking key.
     *
     * @param string $payload Payload to mask or unmask.
     * @param string $mask Four-byte masking key.
     * @return string Masked payload.
     */
    private static function mask(string $payload, string $mask): string
    {
        $length = strlen($payload);

        if ($length === 0) {
            return '';
        }

        return $payload ^ substr(str_repeat($mask, intdiv($length, 4) + 1), 0, $length);
    }

    /**
     * Run a stream operation with PHP warnings held back.
     *
     * Stream functions report failure through return values — false connects,
     * empty reads, feof — and every call site here converts those into
     * exceptions or idle results. The warnings would only duplicate what the
     * throw already says, so they are swallowed at this single choke point
     * instead of with an operator at each call site.
     *
     * @template T
     * @param \Closure(): T $call Stream operation to invoke.
     * @return T Whatever the operation returns.
     */
    private static function quietly(Closure $call): mixed
    {
        set_error_handler(static fn(): bool => true);

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Read one frame, waiting until the deadline for its bytes to arrive.
     *
     * @param float $deadline Timestamp after which an incomplete frame reads as idle.
     * @return array{0: bool, 1: int, 2: string}|null Fin flag, opcode and payload, or null on an idle deadline.
     * @throws \RuntimeException When the connection is gone.
     */
    private function readFrame(float $deadline): ?array
    {
        while (true) {
            $frame = self::decode($this->buffer);

            if ($frame !== null) {
                $this->buffer = substr($this->buffer, $frame['consumed']);

                return [$frame['fin'], $frame['opcode'], $frame['payload']];
            }

            if (!$this->fill($deadline)) {
                return null;
            }
        }
    }

    /**
     * Pull whatever the socket has into the buffer, waiting until the deadline for something to arrive.
     *
     * TLS streams decrypt into their own buffer, which stream_select cannot
     * see — so reads come first, and the wait happens only once a read has
     * come back empty. False on a deadline with nothing new.
     *
     * @param float $deadline Timestamp after which waiting reads as idle.
     * @return bool True when new bytes arrived, false on an idle deadline.
     * @throws \RuntimeException When the connection is gone.
     */
    private function fill(float $deadline): bool
    {
        while (true) {
            if ($this->closed) {
                throw new RuntimeException('The WebSocket is closed.');
            }

            set_error_handler(static fn(): bool => true);

            try {
                $chunk = fread($this->stream, 65536);
            } finally {
                restore_error_handler();
            }

            if ($chunk !== false && $chunk !== '') {
                $this->buffer .= $chunk;

                return true;
            }

            if (feof($this->stream)) {
                $this->closed = true;
                fclose($this->stream);

                throw new RuntimeException('The peer closed the WebSocket.');
            }

            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                return false;
            }

            $read = [$this->stream];
            $write = null;
            $except = null;

            $seconds = (int)floor($remaining);
            $micro = (int)(($remaining - $seconds) * 1_000_000);

            $ready = self::quietly(
                static function () use (&$read, &$write, &$except, $seconds, $micro): int|false {
                    return stream_select($read, $write, $except, $seconds, $micro);
                },
            );

            if ($ready === false) {
                throw new RuntimeException('Waiting on the WebSocket failed.');
            }
        }
    }

    /**
     * Write every byte, waiting for the socket to accept more when it will not take all at once.
     *
     * @param string $bytes Encoded frame bytes to write.
     * @return void
     * @throws \RuntimeException When the connection is gone or the write fails.
     */
    private function write(string $bytes): void
    {
        if ($this->closed) {
            throw new RuntimeException('The WebSocket is closed.');
        }

        $offset = 0;
        $length = strlen($bytes);
        $deadline = microtime(true) + 10;

        while ($offset < $length) {
            $written = self::quietly(fn(): int|false => fwrite($this->stream, substr($bytes, $offset)));

            if ($written === false) {
                throw new RuntimeException('Writing to the WebSocket failed.');
            }

            $offset += $written;

            if ($offset < $length) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Writing to the WebSocket timed out.');
                }

                $read = null;
                $write = [$this->stream];
                $except = null;

                self::quietly(
                    static function () use (&$read, &$write, &$except): int|false {
                        return stream_select($read, $write, $except, 1);
                    },
                );
            }
        }
    }

    /**
     * Mark the connection closed by the peer and report its close code.
     *
     * @param string $payload Close frame payload holding the close code.
     * @return never
     * @throws \RuntimeException Always, reporting the peer close and its code.
     */
    private function closedByPeer(string $payload): never
    {
        $this->closed = true;
        fclose($this->stream);

        $code = 0;
        $unpacked = strlen($payload) >= 2 ? unpack('n', substr($payload, 0, 2)) : false;

        if ($unpacked !== false) {
            $code = $unpacked[1];
        }

        throw new RuntimeException('The peer closed the WebSocket' . ($code ? " ({$code})" : '') . '.');
    }

    /**
     * Swallow a goodbye-frame failure while closing an already-gone socket.
     *
     * @return void
     */
    private function swallowCloseFailure(): void
    {
    }
}
