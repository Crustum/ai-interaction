<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\SlackSocket;

use Crustum\AiInteraction\Transport\Socket\WebSocket;

/**
 * Live Socket Mode connection over the shared WebSocket codec.
 */
final readonly class WebSocketConnection implements SlackSocketConnection
{
    /**
     * @param \Crustum\AiInteraction\Transport\Socket\WebSocket $socket Connected socket.
     */
    public function __construct(private WebSocket $socket)
    {
    }

    /**
     * Wait up to $timeout seconds for a complete text message.
     *
     * @param float $timeout Seconds to wait for a complete message.
     * @return string|null Complete message, or null on an idle deadline.
     */
    public function receive(float $timeout): ?string
    {
        return $this->socket->receive($timeout);
    }

    /**
     * Send a text message.
     *
     * @param string $payload Message payload.
     * @return void
     */
    public function send(string $payload): void
    {
        $this->socket->send($payload);
    }

    /**
     * Close the connection.
     *
     * @return void
     */
    public function close(): void
    {
        $this->socket->close();
    }
}
