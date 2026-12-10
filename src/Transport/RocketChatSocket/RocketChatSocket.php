<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\RocketChatSocket;

use Cake\Log\Log;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\RocketChat\RocketChatException;
use Crustum\AiInteraction\Transport\RocketChat\RocketChatParser;
use Crustum\AiInteraction\Transport\Socket\WebSocket;
use RuntimeException;

/**
 * Rocket.Chat inbound-only DDP subscription.
 *
 * The protocol is split the way Rocket.Chat itself now recommends: DDP
 * method calls are deprecated in favor of REST, while subscriptions remain
 * the live event channel. So this class listens inbound-only — a
 * `stream-room-messages` subscription riding the shared transport WebSocket
 * frame codec — and leaves everything else (post, update, user lookup, DM
 * open) to `RocketChatClient` over REST.
 *
 * The DDP handshake is connect, login with the resume token, one
 * subscription per watched room. A dropped socket is discarded and
 * reconnected lazily on the next receive, with a short backoff so a dead
 * server does not spin the session loop. Pings are answered on the way, and
 * nothing else needs acknowledging: DDP has no envelope acks.
 */
class RocketChatSocket
{
    /**
     * DDP connection, reused across receives until it drops.
     */
    private ?WebSocket $socket = null;

    /**
     * Earliest time a new connection may be attempted; holds back reconnection after a failure.
     */
    private float $connectAfter = 0.0;

    /**
     * Rooms with a live DDP subscription on the current socket.
     *
     * @var list<string>
     */
    private array $subscribed = [];

    /**
     * Rooms to subscribe to whenever the socket (re)connects.
     *
     * @var list<string>
     */
    private array $rooms = [];

    /**
     * Next DDP message id.
     */
    private int $nextId = 0;

    /**
     * @param string $serverUrl Rocket.Chat base URL (https://… for a hosted server).
     * @param string $userId User id owning the personal access token.
     * @param string $authToken Personal access token used for login.
     * @param string $room Room id to subscribe to; empty subscribes to nothing yet (see subscribe()).
     * @param int $timeout Default handshake timeout in seconds for a single call.
     */
    public function __construct(
        private readonly string $serverUrl,
        private readonly string $userId,
        private readonly string $authToken,
        string $room = '',
        private readonly int $timeout = 15,
    ) {
        if (trim($this->serverUrl) === '') {
            throw new RocketChatException(__d('crustum/ai_interaction', 'No Rocket.Chat server URL. Set it to your server base URL.'));
        }

        if (trim($this->userId) === '') {
            throw new RocketChatException(__d('crustum/ai_interaction', 'No Rocket.Chat user id. Copy it from the user profile.'));
        }

        if (trim($this->authToken) === '') {
            throw new RocketChatException(__d('crustum/ai_interaction', 'No Rocket.Chat auth token. Create a personal access token.'));
        }

        if ($room !== '') {
            $this->rooms[] = $room;
        }
    }

    /**
     * Watch one more room, subscribing immediately when already connected.
     *
     * @param string $room Room id to subscribe to.
     * @return void
     */
    public function subscribe(string $room): void
    {
        if ($room === '' || in_array($room, $this->rooms, true)) {
            return;
        }

        $this->rooms[] = $room;

        if ($this->socket instanceof WebSocket && !in_array($room, $this->subscribed, true)) {
            $this->sendSubscription($this->socket, $room);
        }
    }

    /**
     * Rooms watched by this subscription.
     *
     * @return list<string> Watched room ids.
     */
    public function rooms(): array
    {
        return $this->rooms;
    }

    /**
     * The room this connection was opened for, or empty when none is watched yet.
     *
     * @return string First watched room id, or empty string.
     */
    public function room(): string
    {
        return $this->rooms[0] ?? '';
    }

    /**
     * Wait up to $timeoutSeconds for messages, normalized to envelopes.
     *
     * Returns the stream-room-messages objects that arrived, one envelope
     * per message. A changed event whose args[0] is a list yields one
     * envelope per message.
     *
     * @param int $timeoutSeconds Seconds to wait for messages to arrive.
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope> Normalized envelopes.
     */
    public function receive(int $timeoutSeconds): array
    {
        $envelopes = [];
        $deadline = microtime(true) + $timeoutSeconds;
        $parser = new RocketChatParser();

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
            } catch (RuntimeException $e) {
                $this->drop();

                if ($envelopes !== []) {
                    break;
                }

                $this->connectAfter = microtime(true) + 5;

                throw $e;
            }

            if ($raw === null) {
                break;
            }

            $frame = json_decode($raw, true);

            if (!is_array($frame)) {
                continue;
            }

            if (($frame['msg'] ?? '') === 'ping') {
                $this->answerPing($socket, $frame);

                continue;
            }

            foreach (self::messagesFrom($frame) as $message) {
                $envelope = $parser->parse($message, $this->userId);

                if ($envelope instanceof InboundEnvelope) {
                    $envelopes[] = $envelope;
                }
            }

            if ($envelopes !== []) {
                $deadline = min($deadline, microtime(true) + 0.05);
            }
        }

        return $envelopes;
    }

    /**
     * Pull message objects out of a DDP frame, if it carries any.
     *
     * A stream-room-messages changed event holds its messages in
     * fields.args, where args[0] is either one message object or a list of
     * them.
     *
     * @param array<string, mixed> $frame Decoded DDP frame.
     * @return list<array<string, mixed>> Normalized message objects.
     */
    public static function messagesFrom(array $frame): array
    {
        if (($frame['msg'] ?? '') !== 'changed' || ($frame['collection'] ?? '') !== 'stream-room-messages') {
            return [];
        }

        $args = (array)(($frame['fields'] ?? [])['args'] ?? []);
        $first = $args[0] ?? null;

        if (!is_array($first)) {
            return [];
        }

        if (isset($first['_id'])) {
            return [$first];
        }

        $messages = [];

        foreach (array_values($first) as $candidate) {
            if (is_array($candidate)) {
                $messages[] = $candidate;
            }
        }

        return $messages;
    }

    /**
     * Pong payload answering a DDP ping.
     *
     * @param array<string, mixed> $frame The ping frame.
     * @return array<string, mixed> Pong frame to send.
     */
    public static function pongFor(array $frame): array
    {
        $pong = ['msg' => 'pong'];

        if (isset($frame['id'])) {
            $pong['id'] = $frame['id'];
        }

        return $pong;
    }

    /**
     * The ws:// or wss:// URL of the DDP endpoint, from the configured base URL.
     *
     * @return string WebSocket URL ending in /websocket.
     */
    public function websocketUrl(): string
    {
        $base = rtrim($this->serverUrl, '/');
        $parts = parse_url($base);

        if (!is_array($parts) || empty($parts['host'])) {
            throw new RocketChatException(__d('crustum/ai_interaction', 'Configured Rocket.Chat server URL is not a URL: {0}', $this->serverUrl));
        }

        $scheme = $parts['scheme'] ?? 'https';
        $ws = strtolower((string)$scheme) === 'http' ? 'ws' : 'wss';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = rtrim((string)($parts['path'] ?? ''), '/') . '/websocket';

        return "{$ws}://{$parts['host']}{$port}{$path}";
    }

    /**
     * The shared DDP connection, opened and handshaked on first use.
     *
     * @return \Crustum\AiInteraction\Transport\Socket\WebSocket Connected socket.
     */
    private function socket(): WebSocket
    {
        if ($this->socket instanceof WebSocket) {
            return $this->socket;
        }

        $url = $this->websocketUrl();
        $socket = $this->connectSocket($url);
        $confirmed = $this->handshake($socket);
        $this->socket = $socket;
        $this->subscribed = $confirmed;

        return $this->socket;
    }

    /**
     * Open one DDP socket.
     *
     * Split for tests: subclasses may override the connection without touching the handshake.
     *
     * @param string $url WebSocket URL ending in /websocket.
     * @return \Crustum\AiInteraction\Transport\Socket\WebSocket Connected socket.
     */
    protected function connectSocket(string $url): WebSocket
    {
        return WebSocket::connect($url, $this->timeout);
    }

    /**
     * Forget the current socket without touching the watch list, so the next
     * receive reconnects and resubscribes from scratch.
     *
     * @return void
     */
    private function drop(): void
    {
        $socket = $this->socket;
        $this->socket = null;

        $this->subscribed = [];

        if ($socket instanceof WebSocket) {
            try {
                $socket->close();
            } catch (RuntimeException) {
                $this->swallowCloseFailure();
            }
        }
    }

    /**
     * Run the DDP opening: connect, login with the resume token, subscribe to
     * every watched room.
     *
     * Rooms the server refuses are skipped with a warning so one missing
     * membership does not kill the whole `all` watch list.
     *
     * @param \Crustum\AiInteraction\Transport\Socket\WebSocket $socket Freshly connected socket.
     * @return list<string> Confirmed room ids.
     */
    private function handshake(WebSocket $socket): array
    {
        $this->send($socket, ['msg' => 'connect', 'version' => '1', 'support' => ['1']]);
        $this->waitFor(
            $socket,
            static fn(array $frame): bool => ($frame['msg'] ?? '') === 'connected',
            __d('crustum/ai_interaction', 'Rocket.Chat never answered the DDP connect.'),
        );

        $loginId = $this->nextMessageId();
        $this->send($socket, [
            'msg' => 'method',
            'id' => $loginId,
            'method' => 'login',
            'params' => [['resume' => $this->authToken]],
        ]);
        $this->waitFor(
            $socket,
            static fn(array $frame): bool => ($frame['msg'] ?? '') === 'result' && ($frame['id'] ?? '') === $loginId,
            __d('crustum/ai_interaction', 'Rocket.Chat refused the DDP login. Is the auth token still valid?'),
        );

        $confirmed = [];

        foreach ($this->rooms as $room) {
            try {
                $this->sendSubscription($socket, $room);
                $confirmed[] = $room;
            } catch (RocketChatException $exception) {
                Log::warning(sprintf(
                    'Rocket.Chat skipped room [%s]: %s',
                    $room,
                    $exception->getMessage(),
                ));
            }
        }

        if ($confirmed === [] && $this->rooms !== []) {
            throw new RocketChatException(__d('crustum/ai_interaction', 'Rocket.Chat confirmed none of the watched rooms. Invite the bot first.'));
        }

        return $confirmed;
    }

    /**
     * Subscribe one room and wait for the server to confirm it.
     *
     * @param \Crustum\AiInteraction\Transport\Socket\WebSocket $socket Connected socket.
     * @param string $room Room id to subscribe to.
     * @return void
     */
    private function sendSubscription(WebSocket $socket, string $room): void
    {
        $subId = $this->nextMessageId();
        $this->send($socket, [
            'msg' => 'sub',
            'id' => $subId,
            'name' => 'stream-room-messages',
            'params' => [$room, false],
        ]);

        if ($this->socket instanceof WebSocket) {
            $this->subscribed[] = $room;
        } else {
            $this->waitFor(
                $socket,
                static fn(array $frame): bool => ($frame['msg'] ?? '') === 'ready'
                    && in_array($subId, (array)($frame['subs'] ?? []), true),
                __d('crustum/ai_interaction', 'Rocket.Chat never confirmed the subscription for room {0}. Is the bot a member of it?', $room),
            );
        }
    }

    /**
     * Wait for one frame matching $match, answering pings on the way.
     *
     * @param \Crustum\AiInteraction\Transport\Socket\WebSocket $socket Connected socket.
     * @param callable(array<string, mixed>): bool $match Whether a frame is the one waited for.
     * @param string $timeoutMessage Error when the deadline passes first.
     * @return array<string, mixed> The matching frame.
     */
    private function waitFor(WebSocket $socket, callable $match, string $timeoutMessage): array
    {
        $deadline = microtime(true) + $this->timeout;

        while (true) {
            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                throw new RocketChatException($timeoutMessage);
            }

            $raw = $socket->receive($remaining);

            if ($raw === null) {
                throw new RocketChatException($timeoutMessage);
            }

            $frame = json_decode($raw, true);

            if (!is_array($frame)) {
                continue;
            }

            if (($frame['msg'] ?? '') === 'ping') {
                $this->answerPing($socket, $frame);

                continue;
            }

            if ($match($frame)) {
                return $frame;
            }
        }
    }

    /**
     * Answer a DDP ping, echoing its id when it carries one.
     *
     * @param \Crustum\AiInteraction\Transport\Socket\WebSocket $socket Connected socket.
     * @param array<string, mixed> $frame The ping frame.
     * @return void
     */
    private function answerPing(WebSocket $socket, array $frame): void
    {
        $socket->send((string)json_encode(self::pongFor($frame)));
    }

    /**
     * Send one DDP frame.
     *
     * @param \Crustum\AiInteraction\Transport\Socket\WebSocket $socket Connected socket.
     * @param array<string, mixed> $frame DDP frame to send.
     * @return void
     */
    private function send(WebSocket $socket, array $frame): void
    {
        $socket->send((string)json_encode($frame));
    }

    /**
     * Next DDP message id.
     *
     * @return string Next id.
     */
    private function nextMessageId(): string
    {
        return (string)++$this->nextId;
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
