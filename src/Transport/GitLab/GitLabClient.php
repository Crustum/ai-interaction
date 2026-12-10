<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\GitLab;

use Cake\Http\Client;
use Cake\Utility\Hash;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Transport\Contract\ChannelRef;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Contract\RateLimit;
use Crustum\AiInteraction\Transport\Contract\SentRef;
use Crustum\AiInteraction\Transport\Contract\SupportsChannels;
use Crustum\AiInteraction\Transport\Contract\SupportsHistory;
use Crustum\AiInteraction\Transport\Contract\SupportsReactions;
use Crustum\AiInteraction\Transport\Contract\SupportsUsers;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Contract\TransportException;
use Crustum\AiInteraction\Transport\Contract\TransportInterface;
use Crustum\AiInteraction\Transport\Contract\UserRef;
use Crustum\AiInteraction\Transport\Git\GitNotesClientTrait;
use Crustum\AiInteraction\Transport\GitLab\Format\Markdown;
use Generator;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * GitLab REST v4 client.
 *
 * Owns private-token auth, project segment encoding, notes CRUD,
 * discussions history, award emoji, and rate-limit handling. Notes are
 * the message analog: root notes and discussion notes both arrive as
 * envelopes, system/internal/confidential notes are filtered by the
 * parser. Account linking and setup stay with the callers.
 *
 * Options: `apiUrl`, `token`, `webhookSecret`, `signingToken`,
 * `botUserId`, `botUsername`, `connection`.
 */
class GitLabClient implements TransportInterface, SupportsChannels, SupportsHistory, SupportsReactions, SupportsUsers
{
    use GitNotesClientTrait;

    /**
     * API base URL.
     *
     * @var string
     */
    public const string BASE_URL = 'https://gitlab.com/api/v4';

    /**
     * Issue marker.
     *
     * @var string
     */
    public const string ISSUE = 'issue';

    /**
     * Merge request marker.
     *
     * @var string
     */
    public const string MERGE_REQUEST = 'mr';

    /**
     * Page size.
     *
     * @var int
     */
    public const int PER_PAGE = 100;

    /**
     * Stable cache TTL in seconds.
     *
     * @var int
     */
    public const int STABLE_TTL = 86400;

    /**
     * Request timeout in seconds.
     *
     * @var int
     */
    public const int API_TIMEOUT = 30;

    /**
     * Webhook timestamp skew in seconds.
     *
     * @var int
     */
    public const int CLOCK_SKEW = 300;

    /**
     * Create a new GitLab client.
     *
     * @param array<string, mixed> $options Client options
     * @param \Cake\Http\Client|null $http Platform HTTP client
     * @param int $rateLimitWaitMax Maximum rate-limit delay waited out inline
     */
    public function __construct(
        protected array $options = [],
        ?Client $http = null,
        protected int $rateLimitWaitMax = 5,
    ) {
        $this->http = $http;
    }

    /**
     * Whether the webhook delivery verifies.
     *
     * Signing token wins when present and the signature header is set;
     * otherwise the plain secret token is compared. Empty configuration
     * never verifies.
     *
     * @param string $body Raw webhook body
     * @param string $webhookId Webhook id header value
     * @param string $timestamp Webhook timestamp header value
     * @param string $signature Signature header value
     * @param string $tokenHeader Secret token header value
     * @return bool
     */
    public function verify(string $body, string $webhookId, string $timestamp, string $signature, string $tokenHeader): bool
    {
        $signing = (string)($this->options['signingToken'] ?? '');

        if ($signing !== '' && $signature !== '') {
            return $this->verifySignature($body, $webhookId, $timestamp, $signature, $signing);
        }

        $secret = (string)($this->options['webhookSecret'] ?? '');

        return $secret !== '' && hash_equals($secret, $tokenHeader);
    }

    /**
     * Whether the signing signature verifies.
     *
     * @param string $body Raw webhook body
     * @param string $webhookId Webhook id header value
     * @param string $timestamp Webhook timestamp header value
     * @param string $signature Signature header value
     * @param string $signing Signing token with optional whsec_ prefix
     * @return bool
     */
    protected function verifySignature(string $body, string $webhookId, string $timestamp, string $signature, string $signing): bool
    {
        if ($webhookId === '' || $timestamp === '' || !is_numeric($timestamp)) {
            return false;
        }

        if (abs(time() - (int)$timestamp) > static::CLOCK_SKEW) {
            return false;
        }

        $key = base64_decode(str_starts_with($signing, 'whsec_') ? substr($signing, 6) : $signing, true);

        if ($key === false || $key === '') {
            return false;
        }

        $expected = 'v1,' . base64_encode(hash_hmac('sha256', $webhookId . '.' . $timestamp . '.' . $body, $key, true));

        return array_any(preg_split('/\s+/', trim($signature)) ?: [], fn(string $candidate): bool => $candidate !== '' && hash_equals($expected, $candidate));
    }

    /**
     * Send a message to a target.
     *
     * Cards render to GitLab Flavored Markdown; plain strings post as
     * written so references stay linkable. Use `sendRaw()` for
     * pre-formatted markdown.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Outbound message
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef
     */
    public function send(Target $target, OutboundMessage $message): SentRef
    {
        if ($message->card instanceof Card) {
            return $this->sendRaw($target, Markdown::render($message->card));
        }

        return $this->sendRaw($target, $message->text ?? '');
    }

    /**
     * Send pre-formatted markdown to a target.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $body Message body
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef
     */
    public function sendRaw(Target $target, string $body): SentRef
    {
        if (trim($body) === '') {
            throw new GitLabException(__d('crustum/ai_interaction', 'GitLab rejects empty notes.'));
        }

        [$type, $iid] = $this->parseThread($target->threadId);
        $result = $this->api('POST', $this->notesPath($target, $type, $iid), ['body' => $body]);

        return new SentRef($this->messageId((string)($result['id'] ?? '')), $result);
    }

    /**
     * Edit a previously sent message.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $messageId Platform message handle
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Replacement message
     * @return void
     */
    public function edit(Target $target, string $messageId, OutboundMessage $message): void
    {
        $body = $message->card instanceof Card ? Markdown::render($message->card) : ($message->text ?? '');

        $this->editRaw($target, $messageId, $body);
    }

    /**
     * Edit a previously sent message with pre-formatted markdown.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $messageId Platform message handle
     * @param string $body Replacement message body
     * @return void
     */
    public function editRaw(Target $target, string $messageId, string $body): void
    {
        [$type, $iid] = $this->parseThread($target->threadId);

        $this->api('PUT', $this->notePath($target, $type, $iid, $this->noteId($messageId)), ['body' => $body]);
    }

    /**
     * Delete a previously sent message.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $messageId Platform message handle
     * @return void
     */
    public function delete(Target $target, string $messageId): void
    {
        [$type, $iid] = $this->parseThread($target->threadId);

        $this->api('DELETE', $this->notePath($target, $type, $iid, $this->noteId($messageId)));
    }

    /**
     * Add an award emoji to a note.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $messageId Platform message handle
     * @param string $emoji Reaction name
     * @return void
     */
    public function addReaction(Target $target, string $messageId, string $emoji): void
    {
        [$type, $iid] = $this->parseThread($target->threadId);

        $this->api('POST', $this->notePath($target, $type, $iid, $this->noteId($messageId)) . '/award_emoji', ['name' => $this->reaction($emoji)]);
    }

    /**
     * Remove the award emoji the bot left itself.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $messageId Platform message handle
     * @param string $emoji Reaction name
     * @return void
     */
    public function removeReaction(Target $target, string $messageId, string $emoji): void
    {
        [$type, $iid] = $this->parseThread($target->threadId);
        $name = $this->reaction($emoji);
        $path = $this->notePath($target, $type, $iid, $this->noteId($messageId)) . '/award_emoji';

        /** @var array<int, array<string, mixed>> $awards */
        $awards = $this->api('GET', $path);

        /** @var array<string, mixed>|null $award */
        $award = collection($awards)
            ->filter(fn(mixed $item): bool => is_array($item) && ($item['name'] ?? null) === $name && $this->isSelfId((string)Hash::get($item, 'user.id', '')))
            ->first();

        if (is_array($award) && isset($award['id'])) {
            $this->api('DELETE', $path . '/' . $award['id']);
        }
    }

    /**
     * Project metadata.
     *
     * @param string $id Project path or numeric id
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef|null
     */
    public function getChannel(string $id): ?ChannelRef
    {
        $project = $this->find($this->projectPath($id));

        return isset($project['path_with_namespace']) ? $this->channel($project) : null;
    }

    /**
     * Find a project by path.
     *
     * @param string $name Project path
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef|null
     */
    public function findChannel(string $name): ?ChannelRef
    {
        $project = $this->find($this->projectPath(ltrim($name, '#@/')));

        return isset($project['path_with_namespace']) ? $this->channel($project) : null;
    }

    /**
     * Channel record.
     *
     * @param array<string, mixed> $project GitLab project
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef
     */
    protected function channel(array $project): ChannelRef
    {
        return new ChannelRef(
            id: (string)($project['path_with_namespace'] ?? ''),
            name: isset($project['name']) ? (string)$project['name'] : null,
        );
    }

    /**
     * Thread history, oldest first after the cursor.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Thread target
     * @param int|null $limit Maximum envelopes
     * @param string|null $cursor Pagination cursor (message id)
     * @return iterable<int, \Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    public function listMessages(Target $target, ?int $limit = null, ?string $cursor = null): iterable
    {
        [$type, $iid, $discussion] = $this->parseThreadWithDiscussion($target->threadId);
        $limit = $limit === null ? 500 : max(1, min($limit, 500));
        $found = $cursor === null;
        $count = 0;

        foreach ($this->pagesNewestFirst($target, $type, $iid, $discussion) as $notes) {
            /** @var array<int, array<string, mixed>> $ordered */
            $ordered = collection($notes)->sortBy(fn(array $note): int => $note['id'] ?? 0, SORT_DESC, SORT_NUMERIC)->toList();

            foreach ($ordered as $note) {
                if (($note['system'] ?? false) === true) {
                    continue;
                }

                $id = $this->messageId((string)($note['id'] ?? ''));

                if ($found) {
                    yield $this->historyEnvelope($target, $note, $id);

                    if (++$count >= $limit) {
                        return;
                    }
                }

                $found = $found || $id === $cursor;
            }
        }
    }

    /**
     * Pages newest first.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $type Resource type
     * @param string $iid Resource iid
     * @param string|null $discussion Discussion id
     * @return \Generator<int, array<int|string, mixed>>
     */
    protected function pagesNewestFirst(Target $target, string $type, string $iid, ?string $discussion): Generator
    {
        $page = 1;

        while (true) {
            /** @var array<int|string, mixed> $notes */
            $notes = $this->api('GET', $this->historyPath($target, $type, $iid, $discussion), [
                'per_page' => static::PER_PAGE,
                'page' => $page++,
                'sort' => 'desc',
                'order_by' => 'created_at',
            ]);

            if ($notes === []) {
                return;
            }

            yield $notes;

            if (count($notes) < static::PER_PAGE) {
                return;
            }
        }
    }

    /**
     * Raw user data for the history envelope.
     *
     * @param array<string, mixed> $note GitLab note
     * @return array<string, mixed>
     */
    protected function envelopeUserData(array $note): array
    {
        return is_array($note['author'] ?? null) ? $note['author'] : [];
    }

    /**
     * Whether the failure is a missing resource.
     *
     * @param \Throwable $exception Request failure
     * @return bool
     */
    protected function isMissingResponse(Throwable $exception): bool
    {
        return $exception instanceof GitLabRequestException
            && $exception->response()->getStatusCode() === 404;
    }

    /**
     * Find a user by name.
     *
     * @param string $username GitLab username
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef|null
     */
    public function findUser(string $username): ?UserRef
    {
        /** @var array<int, array<string, mixed>> $users */
        $users = $this->api('GET', 'users', ['username' => ltrim($username, '@')]);

        /** @var array<string, mixed>|null $user */
        $user = collection($users)->first();

        return is_array($user) && isset($user['username']) ? $this->userRef($user) : null;
    }

    /**
     * User by id or username.
     *
     * @param string $id User id or username
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef|null
     */
    public function getUser(string $id): ?UserRef
    {
        if (ctype_digit($id)) {
            $user = $this->find('users/' . $id);

            return isset($user['username']) ? $this->userRef($user) : null;
        }

        return $this->findUser($id);
    }

    /**
     * Bot username, resolved once per process.
     *
     * @return string
     */
    public function botUsername(): string
    {
        $override = (string)($this->options['botUsername'] ?? '');

        if ($override !== '') {
            return $override;
        }

        return (string)$this->rememberCached($this->cacheKey('GitLab-username', $this->option('connection'), $this->baseUri()), static::STABLE_TTL, fn(): string => (string)($this->bot()['username'] ?? ''));
    }

    /**
     * Bot user id, resolved once per process.
     *
     * @return string
     */
    public function botUserId(): string
    {
        $override = (string)($this->options['botUserId'] ?? '');

        if ($override !== '') {
            return $override;
        }

        return (string)$this->rememberCached($this->cacheKey('GitLab-userid', $this->option('connection'), $this->baseUri()), static::STABLE_TTL, fn(): string => (string)($this->bot()['id'] ?? ''));
    }

    /**
     * Bot user record.
     *
     * @return array<string, mixed>
     */
    protected function bot(): array
    {
        try {
            return $this->api('GET', 'user');
        } catch (GitLabRequestException) {
            return [];
        }
    }

    /**
     * Neutral user reference.
     *
     * @param array<string, mixed> $data GitLab user data
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef
     */
    public function userRef(array $data): UserRef
    {
        $id = (string)($data['id'] ?? '');
        $username = isset($data['username']) ? (string)$data['username'] : null;

        return new UserRef(
            id: $id,
            username: $username,
            name: isset($data['name']) ? (string)$data['name'] : null,
            isBot: $username !== null && $username !== '' && $username === $this->botUsername(),
            isSelf: $id !== '' && $id === $this->botUserId(),
        );
    }

    /**
     * Whether the text mentions the bot outside code and quotes.
     *
     * @param string $text Message text
     * @return bool
     */
    public function isMention(string $text): bool
    {
        $handle = $this->botUsername();

        if ($handle === '') {
            return false;
        }

        $stripped = (string)preg_replace(['/```.*?```/s', '/`[^`\n]*`/', '/^>.*$/m'], '', $text);

        return preg_match('/(?<![\w.-])@' . preg_quote($handle, '/') . '(?![a-z0-9-])/i', $stripped) === 1;
    }

    /**
     * Thread target: resource type plus iid.
     *
     * @param string|null $threadId Thread identifier
     * @return array{0: string, 1: string}
     */
    public function parseThread(?string $threadId): array
    {
        [$type, $iid] = $this->parseThreadWithDiscussion($threadId);

        return [$type, $iid];
    }

    /**
     * Thread target with optional discussion.
     *
     * @param string|null $threadId Thread identifier
     * @return array{0: string, 1: string, 2: string|null}
     */
    public function parseThreadWithDiscussion(?string $threadId): array
    {
        $segments = explode(':', (string)$threadId);

        if (count($segments) < 2 || !in_array($segments[0], [static::ISSUE, static::MERGE_REQUEST], true) || $segments[1] === '') {
            throw new GitLabException(__d('crustum/ai_interaction', 'GitLab messages require an issue or merge request thread.'));
        }

        return [$segments[0], $segments[1], $segments[2] ?? null];
    }

    /**
     * Message id.
     *
     * @param string $id GitLab note id
     * @return string
     */
    public function messageId(string $id): string
    {
        return 'note:' . $id;
    }

    /**
     * Note id for the message handle.
     *
     * @param string $messageId Platform message handle
     * @return string
     */
    protected function noteId(string $messageId): string
    {
        [$prefix, $id] = array_pad(explode(':', $messageId, 2), 2, '');

        if ($prefix !== 'note' || $id === '') {
            throw new GitLabException(__d('crustum/ai_interaction', 'Unable to resolve the GitLab note [{0}].', $messageId));
        }

        return $id;
    }

    /**
     * Reaction name.
     *
     * @param string $emoji Reaction name
     * @return string
     */
    protected function reaction(string $emoji): string
    {
        $name = trim($emoji, ':');

        return match ($name) {
            '+1' => 'thumbsup',
            '-1' => 'thumbsdown',
            default => $name,
        };
    }

    /**
     * Whether the user id is the bot.
     *
     * @param string $id GitLab user id
     * @return bool
     */
    protected function isSelfId(string $id): bool
    {
        $bot = $this->botUserId();

        return $id !== '' && $bot !== '' && $id === $bot;
    }

    /**
     * Notes path for the thread.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $type Resource type
     * @param string $iid Resource iid
     * @return string
     */
    protected function notesPath(Target $target, string $type, string $iid): string
    {
        return $this->resourcePath($target, $type, $iid) . '/notes';
    }

    /**
     * Note path for the message.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $type Resource type
     * @param string $iid Resource iid
     * @param string $noteId Note id
     * @return string
     */
    protected function notePath(Target $target, string $type, string $iid, string $noteId): string
    {
        return $this->notesPath($target, $type, $iid) . '/' . $noteId;
    }

    /**
     * History path for the thread.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $type Resource type
     * @param string $iid Resource iid
     * @param string|null $discussion Discussion id
     * @return string
     */
    protected function historyPath(Target $target, string $type, string $iid, ?string $discussion): string
    {
        if ($discussion === null) {
            return $this->notesPath($target, $type, $iid);
        }

        return $this->resourcePath($target, $type, $iid) . '/discussions/' . rawurlencode($discussion) . '/notes';
    }

    /**
     * Resource path for the thread.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $type Resource type
     * @param string $iid Resource iid
     * @return string
     */
    protected function resourcePath(Target $target, string $type, string $iid): string
    {
        $resource = $type === static::MERGE_REQUEST ? 'merge_requests' : 'issues';

        return $this->projectPath($target->channelId) . '/' . $resource . '/' . rawurlencode($iid);
    }

    /**
     * Project path.
     *
     * @param string $project Project path or numeric id
     * @return string
     */
    protected function projectPath(string $project): string
    {
        return 'projects/' . (ctype_digit($project) ? $project : rawurlencode($project));
    }

    /**
     * GitLab API call.
     *
     * @param string $method API method
     * @param string $path API path
     * @param array<string, mixed> $params API parameters
     * @return array<string, mixed>
     */
    public function api(string $method, string $path, array $params = []): array
    {
        /** @var array<string, mixed>|null $result */
        $result = json_decode((string)$this->apiResponse($method, $path, $params)->getBody(), true);

        return is_array($result) ? $result : [];
    }

    /**
     * GitLab API response with rate-limit handling.
     *
     * @param string $method API method
     * @param string $path API path
     * @param array<string, mixed> $params API parameters
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function apiResponse(string $method, string $path, array $params = []): ResponseInterface
    {
        return $this->request($method, $path, $params);
    }

    /**
     * Platform label for API error messages.
     *
     * @return string
     */
    protected function apiLabel(): string
    {
        return 'GitLab';
    }

    /**
     * GitLab API request with rate-limit handling.
     *
     * @param string $method API method
     * @param string $path API path
     * @param array<string, mixed> $params API parameters
     * @param bool $retry Whether to wait out rate limits once
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function request(string $method, string $path, array $params, bool $retry = true): ResponseInterface
    {
        return $this->executeRequest($method, $path, $retry, fn(): ResponseInterface => $this->dispatch($method, $path, $params));
    }

    /**
     * Single GitLab API attempt.
     *
     * @param string $method API method
     * @param string $path API path
     * @param array<string, mixed> $params API parameters
     * @return \Psr\Http\Message\ResponseInterface
     */
    protected function dispatch(string $method, string $path, array $params): ResponseInterface
    {
        $options = [
            'headers' => array_filter([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'PRIVATE-TOKEN' => $this->option('token') === '' ? null : $this->option('token'),
            ], fn(mixed $value): bool => $value !== null),
            'timeout' => static::API_TIMEOUT,
        ];

        return match ($method) {
            'GET' => $this->http()->get($this->url($path), $params, $options),
            'POST' => $this->http()->post($this->url($path), json_encode($params) ?: '{}', [...$options, 'type' => 'json']),
            'PUT' => $this->http()->put($this->url($path), json_encode($params) ?: '{}', [...$options, 'type' => 'json']),
            'DELETE' => $this->http()->delete($this->url($path), $params, $options),
            default => throw new GitLabException(__d('crustum/ai_interaction', 'GitLab API call [{0} {1}] uses an unsupported method.', $method, $path)),
        };
    }

    /**
     * API error for a failed HTTP attempt.
     *
     * @param \Psr\Http\Client\ClientExceptionInterface $exception HTTP failure
     * @param string $method API method
     * @param string $path API path
     * @return \Crustum\AiInteraction\Transport\Contract\TransportException
     */
    protected function wrapClientException(ClientExceptionInterface $exception, string $method, string $path): TransportException
    {
        return new GitLabException(__d('crustum/ai_interaction', 'GitLab API call [{0} {1}] failed: {2}', $method, $path, $exception->getMessage()), $exception->getCode(), $exception);
    }

    /**
     * Request exception for a rejected call.
     *
     * @param string $message Failure message
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return \Crustum\AiInteraction\Transport\Contract\TransportException
     */
    protected function newRequestException(string $message, ResponseInterface $response): TransportException
    {
        return new GitLabRequestException($message, $response);
    }

    /**
     * Rate limited exception for a rejected call.
     *
     * @param string $message Failure message
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @param int $retryAfter Retry delay in seconds
     * @return \Crustum\AiInteraction\Transport\Contract\TransportException
     */
    protected function newRateLimitedException(string $message, ResponseInterface $response, int $retryAfter): TransportException
    {
        return new RateLimitedException($message, $response, $retryAfter);
    }

    /**
     * API result, tolerating a missing resource.
     *
     * @param string $path API path
     * @return array<string, mixed>
     */
    public function find(string $path): array
    {
        return $this->findResource(fn(): array => $this->api('GET', $path));
    }

    /**
     * Whether the response rejects long notes.
     *
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return bool
     */
    protected static function isTooLong(ResponseInterface $response): bool
    {
        if ($response->getStatusCode() !== 400 && $response->getStatusCode() !== 422) {
            return false;
        }

        $body = strtolower((string)$response->getBody());

        return str_contains($body, 'too long') || str_contains($body, '1 mib');
    }

    /**
     * Retry delay for the platform response.
     *
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return int|null
     */
    public function rateLimitDelay(ResponseInterface $response): ?int
    {
        if ($response->getStatusCode() !== 429) {
            return null;
        }

        return RateLimit::fromHeader($response->getHeaderLine('Retry-After')) ?? RateLimit::FALLBACK;
    }

    /**
     * Base API URL for the client.
     *
     * @return string
     */
    protected function baseUrl(): string
    {
        return rtrim((string)($this->options['apiUrl'] ?? static::BASE_URL), '/');
    }

    /**
     * Base URI for cache scoping.
     *
     * @return string
     */
    protected function baseUri(): string
    {
        return $this->baseUrl();
    }
}
