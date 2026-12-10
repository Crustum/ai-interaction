<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\RocketChat;

use Cake\Http\Client;
use Cake\Http\Client\Response;
use Cake\Log\Log;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Contract\RateLimit;
use Crustum\AiInteraction\Transport\Contract\SentRef;
use Crustum\AiInteraction\Transport\Contract\SupportsDirectMessages;
use Crustum\AiInteraction\Transport\Contract\SupportsHistory;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Contract\TransportInterface;
use Crustum\AiInteraction\Transport\Contract\UserRef;
use Crustum\AiInteraction\Transport\RocketChat\Format\Cards;
use Crustum\AiInteraction\Transport\RocketChat\Format\Markdown;
use RuntimeException;

/**
 * Rocket.Chat REST client.
 *
 * Performs everything except the live event channel over REST with
 * `X-User-Id` / `X-Auth-Token` headers: posting and editing messages,
 * user lookup, direct-message open via `im.create` with an `im.list`
 * fallback, and room history reads. The DDP half lives in `RocketChatSocket`;
 * this class never opens a socket.
 */
class RocketChatClient implements TransportInterface, SupportsDirectMessages, SupportsHistory
{
    /**
     * When message updates may resume after a rate-limit refusal.
     */
    private float $updateCooldownUntil = 0.0;

    /**
     * Underlying HTTP client, built lazily so tests can pass mocks via statics.
     */
    private Client $http;

    /**
     * @param string $serverUrl Rocket.Chat base URL (https://… for a hosted server).
     * @param string $userId User id owning the personal access token.
     * @param string $authToken Personal access token used for REST.
     * @param int $timeout Request timeout in seconds.
     * @param \Cake\Http\Client|null $http Injected HTTP client, mainly for tests.
     * @param int $maxInlineWait Maximum rate-limit delay in seconds slept through inline.
     */
    public function __construct(
        private readonly string $serverUrl,
        private readonly string $userId,
        private readonly string $authToken,
        private readonly int $timeout = 15,
        ?Client $http = null,
        private readonly int $maxInlineWait = RateLimit::INLINE_MAX,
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

        $this->http = $http ?? new Client(['timeout' => $this->timeout]);
    }

    /**
     * Who this client speaks as — the configured user id.
     *
     * @return string Configured user id.
     */
    public function botUserId(): string
    {
        return $this->userId;
    }

    /**
     * Send a message to a room.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Outbound message.
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef Sent message handle.
     */
    public function send(Target $target, OutboundMessage $message): SentRef
    {
        $payload = $this->renderOutbound($target, $message);

        $response = $this->post('/api/v1/chat.sendMessage', ['message' => $payload]);
        $sent = (array)($response['message'] ?? $response['result'] ?? []);
        $id = (string)($sent['_id'] ?? '');

        if ($id === '') {
            throw new RocketChatException(__d('crustum/ai_interaction', 'Rocket.Chat did not return a message id. Is the bot a member of the room?'));
        }

        return new SentRef($id, $response);
    }

    /**
     * Edit a previously sent message.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Replacement message.
     * @return void
     */
    public function edit(Target $target, string $messageId, OutboundMessage $message): void
    {
        if (microtime(true) < $this->updateCooldownUntil) {
            return;
        }

        $text = $this->renderText($message);

        try {
            $this->post('/api/v1/chat.update', [
                'roomId' => $target->channelId,
                'msgId' => $messageId,
                'text' => $text,
            ]);
        } catch (RocketChatRateLimitedException $rocketChatRateLimitedException) {
            $this->updateCooldownUntil = microtime(true) + $rocketChatRateLimitedException->retryAfter() + 1;

            throw $rocketChatRateLimitedException;
        }
    }

    /**
     * Delete a previously sent message.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string $messageId Platform message handle.
     * @return void
     */
    public function delete(Target $target, string $messageId): void
    {
        $this->post('/api/v1/chat.delete', [
            'roomId' => $target->channelId,
            'msgId' => $messageId,
        ]);
    }

    /**
     * Room history, newest last.
     *
     * Reads one page of `channels.messages`; callers paginate with the
     * cursor (a message offset) when they need more than `limit` messages.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Room to read.
     * @param int|null $limit Maximum messages to return.
     * @param string|null $cursor Pagination cursor (message offset).
     * @return iterable<int, \Crustum\AiInteraction\Transport\Contract\InboundEnvelope> History envelopes.
     */
    public function listMessages(Target $target, ?int $limit = null, ?string $cursor = null): iterable
    {
        $limit = $limit === null ? 50 : max(1, min($limit, 500));
        $offset = max(0, (int)($cursor ?? 0));
        $channelId = $target->channelId;
        $paths = [
            '/api/v1/channels.messages?roomId=' . urlencode($channelId) . '&count=' . $limit . '&offset=' . $offset,
            '/api/v1/groups.history?roomId=' . urlencode($channelId) . '&count=' . $limit . '&offset=' . $offset,
            '/api/v1/im.history?roomId=' . urlencode($channelId) . '&count=' . $limit . '&offset=' . $offset,
        ];

        $response = null;
        $lastException = null;

        foreach ($paths as $query) {
            try {
                $response = $this->get($query);

                break;
            } catch (RocketChatRequestException $exception) {
                $lastException = $exception;
            }
        }

        if (!is_array($response)) {
            throw $lastException;
        }

        $messages = (array)($response['messages'] ?? []);
        $parser = new RocketChatParser();
        $envelopes = [];

        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }

            $envelope = $parser->parse($message, $this->userId);

            if ($envelope instanceof InboundEnvelope) {
                $envelopes[] = $envelope;
            }
        }

        return $envelopes;
    }

    /**
     * Post a message to a room, returning its id for later edits.
     *
     * Kept for the Panifex pump shape; new code prefers `send()`.
     *
     * @param string $room Room id to post into.
     * @param string $text Message text.
     * @param list<array<string, mixed>>|null $attachments Legacy attachment widgets, if any.
     * @return string The message id, which is how Rocket.Chat names a message for editing.
     */
    public function postMessage(string $room, string $text, ?array $attachments = null): string
    {
        return $this->send(new Target($room), $this->outbound($text, $attachments))->id;
    }

    /**
     * Update a previously posted message in place.
     *
     * Kept for the Panifex pump shape; new code prefers `edit()`.
     *
     * @param string $room Room id holding the message.
     * @param string $msgId Id of the message to update.
     * @param string $text Replacement text.
     * @return void
     */
    public function updateMessage(string $room, string $msgId, string $text): void
    {
        $this->edit(new Target($room), $msgId, OutboundMessage::text($text));
    }

    /**
     * The direct-message room with a user, opened if it has not been.
     *
     * Goes through `im.create`, not `im.open`: current servers require a
     * roomId on `im.open`, so opening by user needs create-by-username plus
     * an `im.list` lookup for the room that already exists.
     *
     * @param string $userId User id to open a direct message with.
     * @return string Direct-message room id.
     */
    public function openDirectMessage(string $userId): string
    {
        $username = (string)($this->get('/api/v1/users.info?userId=' . urlencode($userId))['user']['username'] ?? '');

        if ($username === '') {
            throw new RocketChatException(__d('crustum/ai_interaction', 'Could not resolve a username for {0}.', $userId));
        }

        try {
            $room = (array)($this->post('/api/v1/im.create', ['username' => $username])['room'] ?? []);
            $id = (string)($room['_id'] ?? $room['rid'] ?? '');

            if ($id !== '') {
                return $id;
            }
        } catch (RuntimeException) {
            $id = $this->findDirectMessage($username);

            if ($id !== '') {
                return $id;
            }

            throw new RocketChatException(__d('crustum/ai_interaction', 'Could not open a direct message with {0}.', $userId));
        }

        $id = $this->findDirectMessage($username);

        if ($id === '') {
            throw new RocketChatException(__d('crustum/ai_interaction', 'Could not open a direct message with {0}.', $userId));
        }

        return $id;
    }

    /**
     * A person's display name, or their id when the server may not say.
     *
     * @param string $userId User id to look up.
     * @return string Display name, or the id itself as a fallback.
     */
    public function userName(string $userId): string
    {
        try {
            $user = (array)($this->get('/api/v1/users.info?userId=' . urlencode($userId))['user'] ?? []);
        } catch (RuntimeException) {
            return $userId;
        }

        return (string)($user['name'] ?? $user['username'] ?? $userId);
    }

    /**
     * Fetch one user reference, or null when the server does not know them.
     *
     * @param string $userId User id to look up.
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef|null User reference, null when unknown.
     */
    public function getUser(string $userId): ?UserRef
    {
        try {
            $user = (array)($this->get('/api/v1/users.info?userId=' . urlencode($userId))['user'] ?? []);
        } catch (RuntimeException) {
            return null;
        }

        if (($user['_id'] ?? $user['username'] ?? null) === null && ($user['name'] ?? null) === null) {
            return null;
        }

        return new UserRef(
            id: (string)($user['_id'] ?? $userId),
            username: isset($user['username']) ? (string)$user['username'] : null,
            name: isset($user['name']) ? (string)$user['name'] : null,
        );
    }

    /**
     * Mention text for a user.
     *
     * @param string $user Username or user id to mention.
     * @return string Mention text.
     */
    public function mention(string $user): string
    {
        return '@' . ltrim($user, '@');
    }

    /**
     * Rocket.Chat error with the fix appended where one is known.
     *
     * @param string $error Server error message.
     * @return string Error with the fix appended where one is known.
     */
    public static function explain(string $error): string
    {
        return match (true) {
            str_contains($error, 'Not allowed') => $error . __d('crustum/ai_interaction', ' — the bot is not a member of the room. Invite it first.'),
            str_contains($error, 'Invalid user') => $error . __d('crustum/ai_interaction', ' — the configured user id is wrong. Copy it from the user profile.'),
            str_contains($error, 'Unauthorized') => $error . __d('crustum/ai_interaction', ' — the token is wrong or revoked. Create a new personal access token.'),
            default => $error,
        };
    }

    /**
     * Build an outbound DTO from plain text plus optional attachments.
     *
     * @param string $text Message text.
     * @param list<array<string, mixed>>|null $attachments Legacy attachments.
     * @return \Crustum\AiInteraction\Transport\Contract\OutboundMessage Outbound message.
     */
    private function outbound(string $text, ?array $attachments): OutboundMessage
    {
        if ($attachments === null) {
            return OutboundMessage::text($text);
        }

        $card = Card::new()->withFallback($text)->withRaw('rocketchat', ['attachments' => $attachments]);

        return new OutboundMessage(text: $text, card: $card);
    }

    /**
     * Render an outbound message to a REST message payload.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Outbound message.
     * @return array<string, mixed> REST message object.
     */
    private function renderOutbound(Target $target, OutboundMessage $message): array
    {
        $text = $this->renderText($message);
        $payload = ['rid' => $target->channelId, 'msg' => $text];
        $attachments = $this->renderAttachments($message);

        if ($attachments !== []) {
            $payload['attachments'] = $attachments;
        }

        $blocks = $this->renderBlocks($message);

        if ($blocks !== []) {
            $payload['blocks'] = $blocks;
        }

        return $payload;
    }

    /**
     * Render outbound text through the Rocket.Chat markdown dialect.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Outbound message.
     * @return string Platform-ready text.
     */
    private function renderText(OutboundMessage $message): string
    {
        if ($message->card instanceof Card) {
            $rendered = Cards::render($message->card);

            if ($message->text !== null && $message->text !== '') {
                return new Markdown()->convert($message->text);
            }

            return $rendered['text'];
        }

        return new Markdown()->convert($message->text ?? '');
    }

    /**
     * Render outbound card attachments, if any.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Outbound message.
     * @return list<array<string, mixed>> Legacy attachments.
     */
    private function renderAttachments(OutboundMessage $message): array
    {
        if (!$message->card instanceof Card) {
            return [];
        }

        $raw = $message->card->raw()['rocketchat']['attachments'] ?? null;

        if (is_array($raw) && $raw !== []) {
            return array_values($raw);
        }

        return Cards::render($message->card)['attachments'];
    }

    /**
     * Render outbound card UIKit blocks, if any.
     *
     * Raw `rocketchat.blocks` payloads win when present; otherwise the card
     * renders to native blocks. Cards without blockable content yield none.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Outbound message.
     * @return list<array<string, mixed>> UIKit blocks.
     */
    private function renderBlocks(OutboundMessage $message): array
    {
        if (!$message->card instanceof Card) {
            return [];
        }

        $raw = $message->card->raw()['rocketchat']['blocks'] ?? null;

        if (is_array($raw) && $raw !== []) {
            return array_values($raw);
        }

        return Cards::renderBlocks($message->card);
    }

    /**
     * Find the existing direct-message room with a username.
     *
     * @param string $username Username to look for among DM memberships.
     * @return string Room id, or empty when no DM with them exists.
     */
    protected function findDirectMessage(string $username): string
    {
        $rooms = (array)($this->get('/api/v1/im.list')['ims'] ?? []);

        foreach ($rooms as $room) {
            if (!is_array($room)) {
                continue;
            }

            $names = array_map(strval(...), (array)($room['usernames'] ?? []));

            if (in_array($username, $names, true)) {
                return (string)($room['_id'] ?? $room['rid'] ?? '');
            }
        }

        return '';
    }

    /**
     * Who this client speaks as.
     *
     * @return array<string, mixed> Authenticated user record from GET /api/v1/me.
     */
    public function me(): array
    {
        return $this->get('/api/v1/me');
    }

    /**
     * Login with username and password, returning the user id and auth token.
     *
     * Used once during setup so operators enter memorable credentials
     * instead of copying the raw user id. The password is never stored;
     * only the returned pair is written to the environment.
     *
     * @param string $serverUrl Rocket.Chat base URL.
     * @param string $username Login username or email.
     * @param string $password Login password.
     * @param \Cake\Http\Client|null $http Injected HTTP client, mainly for tests.
     * @param int $timeout Request timeout in seconds.
     * @return array{userId: string, authToken: string} Credentials for REST and DDP resume.
     */
    public static function login(
        string $serverUrl,
        string $username,
        string $password,
        ?Client $http = null,
        int $timeout = 15,
    ): array {
        $serverUrl = rtrim(trim($serverUrl), '/');
        $username = trim($username);

        if ($serverUrl === '' || $username === '' || $password === '') {
            throw new RocketChatException(__d('crustum/ai_interaction', 'Rocket.Chat login needs a server URL, username, and password.'));
        }

        $client = $http ?? new Client(['timeout' => $timeout]);
        $response = $client->post(
            $serverUrl . '/api/v1/login',
            (string)json_encode(['user' => $username, 'password' => $password]),
            ['headers' => ['Content-Type' => 'application/json'], 'timeout' => $timeout],
        );
        /** @var mixed $decoded */
        $decoded = json_decode((string)$response->getBody(), true);

        if (!is_array($decoded)) {
            throw new RocketChatException(__d('crustum/ai_interaction', 'Rocket.Chat refused /api/v1/login: invalid response.'));
        }

        $data = (array)($decoded['data'] ?? []);
        $userId = (string)($data['userId'] ?? $data['userID'] ?? '');
        $authToken = (string)($data['authToken'] ?? '');

        if (($decoded['status'] ?? '') !== 'success' && ($decoded['success'] ?? false) !== true) {
            $reason = (string)($decoded['error'] ?? $decoded['message'] ?? (string)$response->getBody());

            throw new RocketChatException(__d('crustum/ai_interaction', 'Rocket.Chat refused /api/v1/login: {0}', self::explain($reason)));
        }

        if ($userId === '' || $authToken === '') {
            throw new RocketChatException(__d('crustum/ai_interaction', 'Rocket.Chat login did not return credentials. Check the username and password.'));
        }

        return ['userId' => $userId, 'authToken' => $authToken];
    }

    /**
     * Room details by room id.
     *
     * Tries public channel info first, then private group info.
     *
     * @param string $roomId Room id to look up.
     * @return array<string, mixed> Room record wrapper with room channel.
     */
    public function roomInfo(string $roomId): array
    {
        $roomId = trim($roomId);

        if ($roomId === '') {
            throw new RocketChatException(__d('crustum/ai_interaction', 'No Rocket.Chat room id. Copy it from the room info panel.'));
        }

        try {
            return $this->get('/api/v1/channels.info?roomId=' . urlencode($roomId));
        } catch (RocketChatRequestException) {
            return $this->get('/api/v1/groups.info?roomId=' . urlencode($roomId));
        }
    }

    /**
     * Rooms the bot can watch, for setup selection.
     *
     * Merges public channels and private groups; each entry carries the
     * room id plus a human label. Failures return an empty list so setup
     * can fall back to manual id entry.
     *
     * @return list<array{id: string, name: string}> Room id plus display name.
     */
    public function listRooms(): array
    {
        $rooms = [];

        foreach (['channels' => '/api/v1/channels.list', 'groups' => '/api/v1/groups.list'] as $key => $path) {
            try {
                $records = (array)($this->get($path)[$key] ?? []);
            } catch (RocketChatException) {
                continue;
            }

            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }

                $id = (string)($record['_id'] ?? '');
                $name = (string)($record['name'] ?? $record['fname'] ?? $id);

                if ($id === '') {
                    continue;
                }

                $rooms[$id] = ['id' => $id, 'name' => $name];
            }
        }

        $list = array_values($rooms);
        usort($list, static fn(array $left, array $right): int => $left['name'] <=> $right['name']);

        return $list;
    }

    /**
     * Direct message rooms the bot joined.
     *
     * Used so `all` mode also covers DMs; without it a DM never
     * reaches the socket because each DM is its own room id.
     *
     * @return list<array{id: string, name: string}> DM room id plus display name.
     */
    public function listDirectRooms(): array
    {
        try {
            $records = (array)($this->get('/api/v1/im.list')['ims'] ?? []);
        } catch (RocketChatException) {
            return [];
        }

        $rooms = [];

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            $id = (string)($record['_id'] ?? '');

            if ($id === '') {
                continue;
            }

            $names = array_map(strval(...), (array)($record['usernames'] ?? []));
            $name = $names !== [] ? __d('crustum/ai_interaction', 'DM: {0}', implode(', ', $names)) : $id;
            $rooms[$id] = ['id' => $id, 'name' => $name];
        }

        $list = array_values($rooms);
        usort($list, static fn(array $left, array $right): int => $left['name'] <=> $right['name']);

        return $list;
    }

    /**
     * Discussion rooms started from the given parent rooms.
     *
     * Discussions are separate rooms with `prid` pointing at the
     * parent; subscribing to them keeps threads started from a
     * watched room working without watching everything.
     *
     * @param list<string> $parentIds Watched parent room ids.
     * @return list<array{id: string, name: string}> Discussion room id plus display name.
     */
    public function listDiscussions(array $parentIds): array
    {
        if ($parentIds === []) {
            return [];
        }

        try {
            $response = $this->get('/api/v1/rooms.get');
        } catch (RocketChatException) {
            return [];
        }

        $records = (array)($response['update'] ?? $response['rooms'] ?? []);
        $parents = array_flip($parentIds);
        $rooms = [];

        foreach ($records as $record) {
            if (!is_array($record)) {
                continue;
            }

            $parent = (string)($record['prid'] ?? '');

            if ($parent === '' || !isset($parents[$parent])) {
                continue;
            }

            $id = (string)($record['_id'] ?? '');

            if ($id === '') {
                continue;
            }

            $name = (string)($record['fname'] ?? $record['name'] ?? $id);
            $rooms[$id] = ['id' => $id, 'name' => $name];
        }

        $list = array_values($rooms);
        usort($list, static fn(array $left, array $right): int => $left['name'] <=> $right['name']);

        return $list;
    }

    /**
     * The REST base URL: the configured server URL without a trailing slash.
     *
     * @return string Base URL for /api/v1/… calls.
     */
    protected function baseUrl(): string
    {
        return rtrim($this->serverUrl, '/');
    }

    /**
     * Perform one Rocket.Chat REST POST and decode the response.
     *
     * Short floods sleep through inline and retry once; longer ones
     * throw as typed rate-limit refusals.
     *
     * @param string $path Path under the base URL.
     * @param array<string, mixed> $payload Request payload.
     * @param bool $retry Whether a short flood may retry once.
     * @return array<string, mixed> Decoded response.
     */
    protected function post(string $path, array $payload, bool $retry = true): array
    {
        $response = $this->http->post(
            $this->baseUrl() . $path,
            (string)json_encode($payload),
            ['headers' => $this->headers(true), 'timeout' => $this->timeout],
        );

        try {
            return $this->decoded($path, $response);
        } catch (RocketChatRateLimitedException $rocketChatRateLimitedException) {
            if ($retry && $this->waitsOut($rocketChatRateLimitedException)) {
                Log::warning(sprintf(
                    'Rocket.Chat rate limit hit [%s], waiting %d seconds before retrying.',
                    $path,
                    $rocketChatRateLimitedException->retryAfter(),
                ));

                sleep($rocketChatRateLimitedException->retryAfter());

                return $this->post($path, $payload, false);
            }

            throw $rocketChatRateLimitedException;
        }
    }

    /**
     * Perform one Rocket.Chat REST GET and decode the response.
     *
     * Short floods sleep through inline and retry once; longer ones
     * throw as typed rate-limit refusals.
     *
     * @param string $path Path under the base URL, including any query string.
     * @param bool $retry Whether a short flood may retry once.
     * @return array<string, mixed> Decoded response.
     */
    protected function get(string $path, bool $retry = true): array
    {
        $response = $this->http->get(
            $this->baseUrl() . $path,
            [],
            ['headers' => $this->headers(false), 'timeout' => $this->timeout],
        );

        try {
            return $this->decoded($path, $response);
        } catch (RocketChatRateLimitedException $rocketChatRateLimitedException) {
            if ($retry && $this->waitsOut($rocketChatRateLimitedException)) {
                Log::warning(sprintf(
                    'Rocket.Chat rate limit hit [%s], waiting %d seconds before retrying.',
                    $path,
                    $rocketChatRateLimitedException->retryAfter(),
                ));

                sleep($rocketChatRateLimitedException->retryAfter());

                return $this->get($path, false);
            }

            throw $rocketChatRateLimitedException;
        }
    }

    /**
     * Request headers for one REST call.
     *
     * @param bool $json Whether the call carries a JSON body.
     * @return array<string, string> Header map.
     */
    private function headers(bool $json): array
    {
        $headers = [
            'X-User-Id' => $this->userId,
            'X-Auth-Token' => $this->authToken,
        ];

        if ($json) {
            $headers['Content-Type'] = 'application/json';
        }

        return $headers;
    }

    /**
     * Decode a REST response, refusing anything the server did not mark successful.
     *
     * @param string $path Path that was called, for error messages.
     * @param \Cake\Http\Client\Response $response HTTP response.
     * @return array<string, mixed> Decoded response.
     */
    private function decoded(string $path, Response $response): array
    {
        /** @var mixed $decoded */
        $decoded = json_decode((string)$response->getBody(), true);

        if (!is_array($decoded) || ($decoded['success'] ?? false) !== true) {
            $reason = is_array($decoded) ? (string)($decoded['error'] ?? (string)$response->getBody()) : (string)$response->getBody();

            throw $this->requestFailed(__d('crustum/ai_interaction', 'Rocket.Chat refused {0}: {1}', $path, self::explain($reason)), $response);
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Failed platform request exception.
     *
     * @param string $message Failure message.
     * @param \Cake\Http\Client\Response $response Platform response.
     * @return \Crustum\AiInteraction\Transport\RocketChat\RocketChatException
     */
    protected function requestFailed(string $message, Response $response): RocketChatException
    {
        $delay = $this->rateLimitDelay($response);

        return $delay === null
            ? new RocketChatRequestException($message, $response)
            : new RocketChatRateLimitedException($message, $response, $delay);
    }

    /**
     * Retry delay for the platform response.
     *
     * Rocket.Chat reports floods in the error text (`You must wait N
     * seconds ...`), not in a Retry-After header.
     *
     * @param \Cake\Http\Client\Response $response Platform response.
     * @return int|null Retry delay in seconds, null when not rate limited.
     */
    protected function rateLimitDelay(Response $response): ?int
    {
        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode((string)$response->getBody(), true);
        $error = is_array($decoded) ? (string)($decoded['error'] ?? '') : '';

        if (preg_match('/wait (\d+) seconds?/', $error, $match) !== 1) {
            return null;
        }

        return (int)$match[1];
    }

    /**
     * Whether the attempt waits out the rate limit.
     *
     * @param \Crustum\AiInteraction\Transport\RocketChat\RocketChatRateLimitedException $exception Rate limited exception.
     * @return bool
     */
    protected function waitsOut(RocketChatRateLimitedException $exception): bool
    {
        return $exception->retryAfter() <= $this->maxInlineWait;
    }
}
