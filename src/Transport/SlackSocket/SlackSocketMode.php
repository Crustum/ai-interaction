<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\SlackSocket;

use Crustum\AiInteraction\Transport\Contract\SocketTransportInterface;
use Crustum\AiInteraction\Transport\Slack\SlackClient;
use Crustum\AiInteraction\Transport\Slack\SlackException;
use Crustum\AiInteraction\Transport\Slack\SlackWebhookParser;
use Crustum\AiInteraction\Transport\Socket\WebSocket;
use RuntimeException;

/**
 * Slack Socket Mode transport.
 *
 * Socket Mode is what lets a machine without a public URL receive Slack
 * events: a WebSocket this side opens to Slack, over which Slack relays
 * Events API callbacks, interactivity payloads, and slash commands.
 * Every envelope is acknowledged the instant it is read, before it is
 * handed to anyone — Slack retries anything not acknowledged within
 * three seconds, and a retried task looks exactly like the same task
 * sent twice.
 *
 * Envelopes leave here as neutral inbound envelopes through the same
 * parser webhooks use, so a message reads the same whichever way in it
 * came.
 */
final class SlackSocketMode implements SocketTransportInterface
{
    /**
     * Open Socket Mode connection, reused across receives until it drops.
     */
    private ?SlackSocketConnection $socket = null;

    /**
     * Earliest time a new connection may be attempted; holds back reconnection after a failure.
     */
    private float $connectAfter = 0.0;

    /**
     * Connection factory.
     *
     * @var callable(string): \Crustum\AiInteraction\Transport\SlackSocket\SlackSocketConnection
     */
    private $connect;

    /**
     * @param \Crustum\AiInteraction\Transport\Slack\SlackClient $client Web API client for the Socket Mode handshake.
     * @param \Crustum\AiInteraction\Transport\Slack\SlackWebhookParser $parser Webhook parser for socket envelopes.
     * @param callable(string): \Crustum\AiInteraction\Transport\SlackSocket\SlackSocketConnection|null $connect Connection factory.
     * @param float $reconnectBackoff Seconds to hold back reconnection after a failure.
     */
    public function __construct(
        private readonly SlackClient $client,
        private readonly SlackWebhookParser $parser,
        ?callable $connect = null,
        private readonly float $reconnectBackoff = 5.0,
    ) {
        $this->connect = $connect ?? static fn(string $url): SlackSocketConnection => new WebSocketConnection(WebSocket::connect($url));
    }

    /**
     * Wait for inbound envelopes over the socket.
     *
     * Already-acknowledged envelopes only; the implementation acks on read
     * before returning, so retries never double-deliver.
     *
     * @param int $timeoutSeconds Seconds to wait for envelopes to arrive.
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope> Inbound envelopes.
     */
    public function receive(int $timeoutSeconds): array
    {
        $envelopes = [];
        $deadline = microtime(true) + $timeoutSeconds;

        while (true) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                break;
            }

            if (microtime(true) < $this->connectAfter) {
                break;
            }

            try {
                $socket = $this->socket();
                $raw = $socket->receive($remaining);
            } catch (RuntimeException $runtimeException) {
                $this->socket = null;

                if ($envelopes !== []) {
                    break;
                }

                $this->connectAfter = microtime(true) + $this->reconnectBackoff;

                throw $runtimeException;
            }

            if ($raw === null) {
                break;
            }

            $message = json_decode($raw, true);

            if (!is_array($message)) {
                continue;
            }

            if (isset($message['envelope_id'])) {
                $socket->send((string)json_encode(['envelope_id' => $message['envelope_id']]));
            }

            $type = (string)($message['type'] ?? '');

            if ($type === 'disconnect') {
                $socket->close();
                $this->socket = null;

                continue;
            }

            if (in_array($type, ['events_api', 'interactive', 'slash_commands'], true)) {
                array_push($envelopes, ...$this->parser->parse((array)($message['payload'] ?? [])));

                $deadline = min($deadline, microtime(true) + 0.05);
            }
        }

        return $envelopes;
    }

    /**
     * The shared Socket Mode connection, opened on first use.
     *
     * @return \Crustum\AiInteraction\Transport\SlackSocket\SlackSocketConnection Connected socket.
     */
    private function socket(): SlackSocketConnection
    {
        if ($this->socket instanceof SlackSocketConnection) {
            return $this->socket;
        }

        $url = $this->client->socketUrl();

        if ($url === '') {
            throw new SlackException(__d('crustum/ai_interaction', 'Slack did not return a Socket Mode URL. Is Socket Mode enabled for the app?'));
        }

        $this->socket = ($this->connect)($url);

        return $this->socket;
    }
}
