<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\SlackSocket;

/**
 * Socket Mode connection.
 *
 * The narrow slice of a WebSocket the Socket Mode pump needs: wait for a
 * text message, send an acknowledgement, close on the way out. Test
 * doubles implement this instead of opening a real connection.
 */
interface SlackSocketConnection
{
    /**
     * Wait up to $timeout seconds for a complete text message.
     *
     * @param float $timeout Seconds to wait for a complete message.
     * @return string|null Complete message, or null on an idle deadline.
     */
    public function receive(float $timeout): ?string;

    /**
     * Send a text message.
     *
     * @param string $payload Message payload.
     * @return void
     */
    public function send(string $payload): void;

    /**
     * Close the connection.
     *
     * @return void
     */
    public function close(): void;
}
