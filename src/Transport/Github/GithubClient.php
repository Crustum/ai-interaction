<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Github;

use Cake\Http\Client;
use Cake\Log\Log;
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
use Crustum\AiInteraction\Transport\Github\Format\Markdown;
use Generator;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * GitHub App REST client.
 *
 * Owns App JWT minting, installation token caching, 401 retries, and
 * rate-limit handling. Channel is always a `owner/repo` string; thread ids
 * are issue numbers or `number:review:reply` review scopes. Account linking
 * and setup stay with the callers of this client.
 *
 * Options: `appId`, `privateKey` (`\n` escapes and `file://` paths work),
 * `baseUrl`, `webhookSecret`, `connection` (cache scope).
 */
class GithubClient implements TransportInterface, SupportsChannels, SupportsHistory, SupportsReactions, SupportsUsers
{
    use GitNotesClientTrait;

    /**
     * API base URL.
     *
     * @var string
     */
    public const string BASE_URL = 'https://api.github.com';

    /**
     * API version.
     *
     * @var string
     */
    public const string API_VERSION = '2022-11-28';

    /**
     * Review thread marker.
     *
     * @var string
     */
    public const string REVIEW_THREAD = 'review';

    /**
     * Issue marker.
     *
     * @var string
     */
    public const string ISSUE = 'issue';

    /**
     * Comment marker.
     *
     * @var string
     */
    public const string COMMENT = 'comment';

    /**
     * Review comment marker.
     *
     * @var string
     */
    public const string REVIEW_COMMENT = 'review_comment';

    /**
     * Page size.
     *
     * @var int
     */
    public const int PER_PAGE = 100;

    /**
     * Token TTL in seconds.
     *
     * @var int
     */
    public const int TOKEN_TTL = 3000;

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
     * Reaction contents.
     *
     * @var array<int, string>
     */
    public const array REACTIONS = ['+1', '-1', 'laugh', 'confused', 'heart', 'hooray', 'rocket', 'eyes'];

    /**
     * Create a new GitHub client.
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
     * Whether the webhook signature is valid.
     *
     * @param string $body Webhook body
     * @param string $signature Signature header value
     * @return bool
     */
    public function verify(string $body, string $signature): bool
    {
        $secret = (string)($this->options['webhookSecret'] ?? '');

        return $secret !== '' && hash_equals(
            'sha256=' . hash_hmac('sha256', $body, $secret),
            $signature,
        );
    }

    /**
     * Send a message to a target.
     *
     * Cards render to GitHub markdown; text is plain and gets escaped.
     * Use `sendRaw()` for pre-formatted markdown.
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

        return $this->sendRaw($target, static::escape($message->text ?? ''));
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
        [$number, $reply] = $this->parseThread($target->threadId);
        $path = $reply === null
            ? 'issues/' . rawurlencode($number) . '/comments'
            : 'pulls/' . rawurlencode($number) . '/comments/' . rawurlencode($reply) . '/replies';

        $result = $this->api('POST', $this->threadPath($target, $path), ['body' => $body]);

        return new SentRef($this->messageId($reply === null ? static::COMMENT : static::REVIEW_COMMENT, (string)($result['id'] ?? '')), $result);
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
        $body = $message->card instanceof Card ? Markdown::render($message->card) : static::escape($message->text ?? '');

        $this->api('PATCH', $this->commentPath($target, $messageId), ['body' => $body]);
    }

    /**
     * Edit a previously sent message with pre-formatted markdown.
     *
     * Markdown strings bypass the plain-text escaping that `edit()` applies.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $messageId Platform message handle
     * @param string $body Replacement message body
     * @return void
     */
    public function editRaw(Target $target, string $messageId, string $body): void
    {
        $this->api('PATCH', $this->commentPath($target, $messageId), ['body' => $body]);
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
        if (str_starts_with($messageId, static::ISSUE . ':')) {
            throw new GithubException(__d('crustum/ai_interaction', 'GitHub cannot delete the body of an issue or pull request.'));
        }

        $this->api('DELETE', $this->commentPath($target, $messageId));
    }

    /**
     * Add a reaction.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $messageId Platform message handle
     * @param string $content Reaction content
     * @return void
     */
    public function addReaction(Target $target, string $messageId, string $content): void
    {
        $this->api('POST', $this->commentPath($target, $messageId) . '/reactions', ['content' => $this->reaction($content)]);
    }

    /**
     * Remove the reaction the bot left itself.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $messageId Platform message handle
     * @param string $content Reaction content
     * @return void
     */
    public function removeReaction(Target $target, string $messageId, string $content): void
    {
        $path = $this->commentPath($target, $messageId) . '/reactions';
        $content = $this->reaction($content);
        $page = 1;

        do {
            /** @var array<int, array<string, mixed>> $reactions */
            $reactions = $this->api('GET', $path, ['content' => $content, 'per_page' => static::PER_PAGE, 'page' => $page++]);
            $received = count($reactions);

            /** @var array<string, mixed>|null $reaction */
            $reaction = collection($reactions)
                ->filter(fn(mixed $item): bool => is_array($item) && ($item['content'] ?? null) === $content && $this->isSelf((string)Hash::get($item, 'user.login', '')))
                ->first();

            if (is_array($reaction) && isset($reaction['id'])) {
                $this->api('DELETE', $path . '/' . $reaction['id']);

                return;
            }
        } while ($received === static::PER_PAGE);
    }

    /**
     * Repository metadata.
     *
     * @param string $id Repository full name
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef
     */
    public function getChannel(string $id): ChannelRef
    {
        return $this->channel($this->api('GET', $this->repositoryPath($id)), $id);
    }

    /**
     * Find a repository by name.
     *
     * @param string $name Repository name
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef|null
     */
    public function findChannel(string $name): ?ChannelRef
    {
        $repository = $this->find($this->repositoryPath(ltrim($name, '#@/')));

        return isset($repository['full_name']) ? $this->channel($repository, (string)$repository['full_name']) : null;
    }

    /**
     * Channel record.
     *
     * @param array<string, mixed> $repository GitHub repository
     * @param string $id Repository full name
     * @return \Crustum\AiInteraction\Transport\Contract\ChannelRef
     */
    protected function channel(array $repository, string $id): ChannelRef
    {
        return new ChannelRef(
            id: (string)($repository['full_name'] ?? $id),
            name: isset($repository['name']) ? (string)$repository['name'] : null,
        );
    }

    /**
     * Thread history, oldest first after the cursor.
     *
     * Pagination walks newest pages first, then yields the thread slice in
     * time order; the cursor is the message id to resume after.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Thread target.
     * @param int|null $limit Maximum envelopes.
     * @param string|null $cursor Pagination cursor (message id).
     * @return iterable<int, \Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    public function listMessages(Target $target, ?int $limit = null, ?string $cursor = null): iterable
    {
        [$number, $reply] = $this->parseThread($target->threadId);
        $type = $reply === null ? static::COMMENT : static::REVIEW_COMMENT;
        $found = $cursor === null;
        $count = 0;

        $limit = $limit === null ? 500 : max(1, min($limit, 500));
        $path = $reply === null
            ? 'issues/' . rawurlencode($number) . '/comments'
            : 'pulls/' . rawurlencode($number) . '/comments';

        foreach ($this->pagesNewestFirst($this->threadPath($target, $path)) as $comments) {
            /** @var array<int, array<string, mixed>> $ordered */
            $ordered = collection($comments)->sortBy(fn(array $comment): int => $comment['id'] ?? 0, SORT_DESC, SORT_NUMERIC)->toList();

            foreach ($ordered as $comment) {
                if (!$this->belongsToThread($comment, $reply)) {
                    continue;
                }

                $id = $this->messageId($type, (string)$comment['id']);

                if ($found) {
                    yield $this->historyEnvelope($target, $comment, $id);

                    if (++$count >= $limit) {
                        return;
                    }
                }

                $found = $found || $id === $cursor;
            }
        }

        if ($reply === null && $found && $count < $limit) {
            $issue = $this->api('GET', $this->threadPath($target, 'issues/' . rawurlencode($number)));

            yield $this->historyEnvelope($target, $issue, $this->messageId(static::ISSUE, $number));
        }
    }

    /**
     * Pages newest first.
     *
     * @param string $path API path
     * @return \Generator<int, array<int|string, mixed>>
     */
    protected function pagesNewestFirst(string $path): Generator
    {
        $first = $this->apiResponse('GET', $path, ['per_page' => static::PER_PAGE]);
        $link = $first->getHeaderLine('Link');

        if (preg_match('/[?&]page=(\d+)[^>]*>;\s*rel="last"/', $link, $last) === 1) {
            for ($page = (int)$last[1]; $page > 1; $page--) {
                yield $this->api('GET', $path, ['per_page' => static::PER_PAGE, 'page' => $page]);
            }
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode((string)$first->getBody(), true);

        yield is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * Whether the comment belongs to the thread.
     *
     * @param array<string, mixed> $comment GitHub comment
     * @param ?string $reply Reply id
     * @return bool
     */
    protected function belongsToThread(array $comment, ?string $reply): bool
    {
        return $reply === null || (string)($comment['in_reply_to_id'] ?? $comment['id'] ?? '') === $reply;
    }

    /**
     * Raw user data for the history envelope.
     *
     * @param array<string, mixed> $comment GitHub comment
     * @return array<string, mixed>
     */
    protected function envelopeUserData(array $comment): array
    {
        return is_array($comment['user'] ?? null) ? $comment['user'] : [];
    }

    /**
     * Whether the failure is a missing resource.
     *
     * @param \Throwable $exception Request failure
     * @return bool
     */
    protected function isMissingResponse(Throwable $exception): bool
    {
        return $exception instanceof GithubRequestException
            && $exception->response()->getStatusCode() === 404;
    }

    /**
     * Find a user by name.
     *
     * @param string $username GitHub username
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef|null
     */
    public function findUser(string $username): ?UserRef
    {
        return $this->getUser($username);
    }

    /**
     * User by id or login.
     *
     * @param string $id User id or login
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef|null
     */
    public function getUser(string $id): ?UserRef
    {
        $user = $this->find('users/' . rawurlencode(ltrim($id, '@')));

        return isset($user['login']) ? $this->userRef($user) : null;
    }

    /**
     * Escaped plain text.
     *
     * @param string $text Plain text
     * @return string
     */
    public static function escape(string $text): string
    {
        return strtr(addcslashes($text, '\\*_~`#>[]|!<&+-'), ['@' => '@&#8203;']);
    }

    /**
     * Installation token.
     *
     * @param string $repository Repository full name
     * @param bool $scoped Whether to scope the token
     * @return string
     */
    public function installationToken(string $repository, bool $scoped = true): string
    {
        if (preg_match('#^[^/\s]+/[^/\s]+$#D', $repository) !== 1) {
            throw new GithubException(__d('crustum/ai_interaction', 'Invalid GitHub repository [{0}].', $repository));
        }

        return $this->accessToken($this->repositoryPath($repository), scope: $scoped ? $repository : null);
    }

    /**
     * Bot login, resolved once per process.
     *
     * @return string
     */
    public function botUsername(): string
    {
        return (string)$this->rememberCached($this->cacheKey('github-login', $this->option('appId')), static::STABLE_TTL, fn(): string => $this->resolveBotUsername());
    }

    /**
     * Remember the installation a webhook delivery names.
     *
     * @param string $repository Repository full name
     * @param string $installationId Installation id
     * @return void
     */
    public function rememberInstallation(string $repository, string $installationId): void
    {
        $this->putCached($this->installationCacheKey($repository), $installationId, static::STABLE_TTL);
        $this->putCached($this->installationCacheKey(''), $installationId, static::STABLE_TTL);
    }

    /**
     * Neutral user reference.
     *
     * @param array<string, mixed> $data GitHub user data
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef
     */
    public function userRef(array $data): UserRef
    {
        $login = (string)($data['login'] ?? '');

        return new UserRef(
            id: $login,
            username: $login === '' ? null : $login,
            name: isset($data['name']) ? (string)$data['name'] : null,
            isBot: ($data['type'] ?? null) === 'Bot',
            isSelf: $this->isSelf($login),
        );
    }

    /**
     * Whether the text mentions the bot.
     *
     * @param string $text Message text
     * @return bool
     */
    public function isMention(string $text): bool
    {
        $handle = (string)preg_replace('/\[bot\]$/i', '', $this->botUsername());

        return preg_match('/(?<![\w.-])@' . preg_quote($handle, '/') . '(?:\[bot\])?(?![a-z0-9-])/i', $text) === 1;
    }

    /**
     * Thread target: issue number plus optional review reply id.
     *
     * @param ?string $threadId Thread identifier
     * @return array{0: string, 1: string|null}
     */
    public function parseThread(?string $threadId): array
    {
        $segments = explode(':', (string)$threadId);

        if ($segments[0] === '') {
            throw new GithubException(__d('crustum/ai_interaction', 'GitHub messages require an issue or pull request thread.'));
        }

        return count($segments) === 3 && $segments[1] === static::REVIEW_THREAD
            ? [$segments[0], $segments[2]]
            : [$segments[0], null];
    }

    /**
     * Message id.
     *
     * @param string $type Message type
     * @param string $id GitHub id
     * @return string
     */
    public function messageId(string $type, string $id): string
    {
        return $type . ':' . $id;
    }

    /**
     * Repository path.
     *
     * @param string $name Repository full name
     * @return string
     */
    public function repositoryPath(string $name): string
    {
        return 'repos/' . implode('/', array_map(rawurlencode(...), explode('/', $name)));
    }

    /**
     * Thread repository path.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $path API path
     * @return string
     */
    public function threadPath(Target $target, string $path): string
    {
        return $this->repositoryPath($target->channelId) . '/' . $path;
    }

    /**
     * Comment path for the message.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $messageId Platform message handle
     * @return string
     */
    public function commentPath(Target $target, string $messageId): string
    {
        [$type, $id] = array_pad(explode(':', $messageId, 2), 2, '');

        return $this->threadPath($target, match ($type) {
            static::COMMENT => 'issues/comments/' . rawurlencode($id),
            static::REVIEW_COMMENT => 'pulls/comments/' . rawurlencode($id),
            static::ISSUE => 'issues/' . rawurlencode($id),
            default => throw new GithubException(__d('crustum/ai_interaction', 'Unable to resolve the GitHub comment [{0}].', $messageId)),
        });
    }

    /**
     * GitHub API call.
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
     * GitHub API response with auth, 401 retry, and rate-limit handling.
     *
     * @param string $method API method
     * @param string $path API path
     * @param array<string, mixed> $params API parameters
     * @param bool $retry Whether to retry once on 401
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function apiResponse(string $method, string $path, array $params = [], bool $retry = true): ResponseInterface
    {
        $token = $this->accessToken($path);

        try {
            return $this->request($method, $path, $params, $token);
        } catch (GithubRequestException $githubRequestException) {
            if (!$retry || $githubRequestException->response()->getStatusCode() !== 401) {
                throw $githubRequestException;
            }

            $this->forgetInstallation($path);

            return $this->apiResponse($method, $path, $params, false);
        }
    }

    /**
     * GitHub API call as the app.
     *
     * @param string $method API method
     * @param string $path API path
     * @param array<string, mixed> $params API parameters
     * @return array<string, mixed>
     */
    public function sendAsApp(string $method, string $path, array $params = []): array
    {
        /** @var array<string, mixed>|null $result */
        $result = json_decode((string)$this->request($method, $path, $params, $this->jwt())->getBody(), true);

        return is_array($result) ? $result : [];
    }

    /**
     * Platform label for API error messages.
     *
     * @return string
     */
    protected function apiLabel(): string
    {
        return 'GitHub';
    }

    /**
     * GitHub API request with rate-limit handling.
     *
     * @param string $method API method
     * @param string $path API path
     * @param array<string, mixed> $params API parameters
     * @param ?string $token Access token
     * @param bool $retry Whether to wait out rate limits once
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function request(string $method, string $path, array $params, ?string $token, bool $retry = true): ResponseInterface
    {
        return $this->executeRequest($method, $path, $retry, fn(): ResponseInterface => $this->dispatch($method, $path, $params, $token));
    }

    /**
     * Single GitHub API attempt.
     *
     * @param string $method API method
     * @param string $path API path
     * @param array<string, mixed> $params API parameters
     * @param ?string $token Access token
     * @return \Psr\Http\Message\ResponseInterface
     */
    protected function dispatch(string $method, string $path, array $params, ?string $token): ResponseInterface
    {
        $options = [
            'headers' => array_filter([
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => static::API_VERSION,
                'Authorization' => $token === null ? null : 'Bearer ' . $token,
            ], fn(mixed $value): bool => $value !== null),
            'timeout' => static::API_TIMEOUT,
        ];

        return match ($method) {
            'GET' => $this->http()->get($this->url($path), $params, $options),
            'POST' => $this->http()->post($this->url($path), $params, [...$options, 'type' => 'json']),
            'PATCH' => $this->http()->patch($this->url($path), $params, [...$options, 'type' => 'json']),
            'DELETE' => $this->http()->delete($this->url($path), $params, $options),
            default => throw new GithubException(__d('crustum/ai_interaction', 'GitHub API call [{0} {1}] uses an unsupported method.', $method, $path)),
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
        return new GithubException(__d('crustum/ai_interaction', 'GitHub API call [{0} {1}] failed: {2}', $method, $path, $exception->getMessage()), $exception->getCode(), $exception);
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
        return new GithubRequestException($message, $response);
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
     * Rate-limit wait note.
     *
     * @param string $method API method
     * @param string $path API path
     * @param int $retryAfter Retry delay in seconds
     * @return void
     */
    protected function logRateLimitWait(string $method, string $path, int $retryAfter): void
    {
        Log::warning(sprintf(
            'GitHub rate limit hit [%s %s], waiting %d seconds before retrying.',
            $method,
            $path,
            $retryAfter,
        ));
    }

    /**
     * Reaction content.
     *
     * @param string $content Reaction content
     * @return string
     */
    protected function reaction(string $content): string
    {
        if (in_array($content, static::REACTIONS, true)) {
            return $content;
        }

        throw new GithubException(__d('crustum/ai_interaction', 'GitHub only supports the reactions [{0}].', implode(', ', static::REACTIONS)));
    }

    /**
     * Whether the login is the bot.
     *
     * @param string $login GitHub login
     * @return bool
     */
    protected function isSelf(string $login): bool
    {
        return strtolower($login) === strtolower($this->botUsername());
    }

    /**
     * Resolve the bot username.
     *
     * @return string
     */
    protected function resolveBotUsername(): string
    {
        $slug = Hash::get($this->sendAsApp('GET', 'app'), 'slug', '');

        if (!is_string($slug) || $slug === '') {
            throw new GithubException(__d('crustum/ai_interaction', 'GitHub did not resolve the App slug. Check the [app_id] and [private_key] connection options.'));
        }

        return $slug . '[bot]';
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
     * Whether the response rejects long messages.
     *
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return bool
     */
    protected static function isTooLong(ResponseInterface $response): bool
    {
        if ($response->getStatusCode() !== 422) {
            return false;
        }

        /** @var array<string, mixed>|null $result */
        $result = json_decode((string)$response->getBody(), true);
        $errors = is_array($result) && isset($result['errors']) && is_array($result['errors']) ? $result['errors'] : [];

        return array_any($errors, fn($error): bool => is_array($error) && str_starts_with((string)($error['message'] ?? ''), 'Body is too long'));
    }

    /**
     * Retry delay for the platform response.
     *
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return ?int
     */
    public function rateLimitDelay(ResponseInterface $response): ?int
    {
        if ($response->getStatusCode() !== 403 && $response->getStatusCode() !== 429) {
            return null;
        }

        $retryAfter = RateLimit::fromHeader($response->getHeaderLine('Retry-After'));

        if ($retryAfter !== null) {
            return $retryAfter;
        }

        $remaining = $response->getHeaderLine('x-ratelimit-remaining');
        $reset = $response->getHeaderLine('x-ratelimit-reset');

        if ($remaining === '0' && is_numeric($reset)) {
            return max(1, (int)$reset - time());
        }

        /** @var array<string, mixed>|null $result */
        $result = json_decode((string)$response->getBody(), true);
        $message = is_array($result) ? (string)($result['message'] ?? '') : '';

        return $remaining === '0' || $response->getStatusCode() === 429 || str_contains(strtolower($message), 'secondary rate limit')
            ? RateLimit::FALLBACK
            : null;
    }

    /**
     * Installation access token.
     *
     * @param string $path API path
     * @param bool $retry Whether to retry once
     * @param ?string $scope Token scope
     * @return string
     */
    protected function accessToken(string $path, bool $retry = true, ?string $scope = null): string
    {
        $installation = $this->installationId($path);

        try {
            return (string)$this->rememberCached($this->tokenCacheKey($installation, $scope), static::TOKEN_TTL, function () use ($installation, $scope): string {
                $repositories = $scope === null ? [] : ['repositories' => [str_contains($scope, '/') ? substr($scope, (int)strrpos($scope, '/') + 1) : $scope]];
                $created = $this->sendAsApp(
                    'POST',
                    'app/installations/' . rawurlencode($installation) . '/access_tokens',
                    $repositories,
                );
                $token = $created['token'] ?? null;

                if (!is_string($token) || $token === '') {
                    throw new GithubException(__d('crustum/ai_interaction', 'GitHub did not issue an access token for the installation [{0}].', $installation));
                }

                return $token;
            });
        } catch (GithubRequestException $githubRequestException) {
            if (!$retry || $githubRequestException instanceof RateLimitedException) {
                throw $githubRequestException;
            }

            $this->forgetInstallation($path);

            return $this->accessToken($path, false, $scope);
        }
    }

    /**
     * Forget the installation.
     *
     * @param string $path API path
     * @return void
     */
    protected function forgetInstallation(string $path): void
    {
        $repository = $this->repositoryOf($path);
        $installation = $this->cached($this->installationCacheKey($repository));

        if (is_string($installation)) {
            $this->forgetCached($this->tokenCacheKey($installation), $this->tokenCacheKey($installation, $repository));
        }

        $this->forgetCached($this->installationCacheKey($repository));
    }

    /**
     * Repository for the path.
     *
     * @param string $path API path
     * @return string
     */
    protected function repositoryOf(string $path): string
    {
        return preg_match('#^repos/([^/]+/[^/]+)#', $path, $matches) === 1 ? $matches[1] : '';
    }

    /**
     * Token cache key.
     *
     * @param string $installation Installation id
     * @param ?string $scope Token scope
     * @return string
     */
    protected function tokenCacheKey(string $installation, ?string $scope = null): string
    {
        return $this->cacheKey('github-token', $this->option('appId'), $installation, ...array_filter([$scope], is_string(...)));
    }

    /**
     * Installation id.
     *
     * @param string $path API path
     * @return string
     */
    protected function installationId(string $path): string
    {
        $repository = $this->repositoryOf($path);

        return (string)$this->rememberCached($this->installationCacheKey($repository), static::STABLE_TTL, function () use ($repository): string {
            $id = $repository === ''
                ? Hash::get($this->sendAsApp('GET', 'app/installations', ['per_page' => 1]), '0.id')
                : Hash::get($this->sendAsApp('GET', "repos/{$repository}/installation"), 'id');

            if ($id === null || $id === '' || is_array($id)) {
                throw new GithubException(__d('crustum/ai_interaction', 'The GitHub App is not installed on any account.'));
            }

            return (string)$id;
        });
    }

    /**
     * Installation cache key.
     *
     * @param string $repository Repository full name
     * @return string
     */
    protected function installationCacheKey(string $repository): string
    {
        return $this->cacheKey('github-installation', $this->option('connection'), $this->option('appId'), $repository);
    }

    /**
     * App JWT.
     *
     * @return string
     */
    protected function jwt(): string
    {
        $encode = fn(string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $now = time();
        $unsigned = $encode((string)json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $encode((string)json_encode([
            'iat' => $now - 60,
            'exp' => $now + 540,
            'iss' => $this->option('appId'),
        ]));

        $key = openssl_pkey_get_private(str_replace('\n', "\n", $this->option('privateKey')));

        if ($key === false || !openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new GithubException(__d('crustum/ai_interaction', 'Unable to sign the GitHub App token. Check the [private_key] connection option.'));
        }

        return $unsigned . '.' . $encode($signature);
    }

    /**
     * Base API URL for the client.
     *
     * @return string
     */
    protected function baseUrl(): string
    {
        return (string)($this->options['baseUrl'] ?? static::BASE_URL);
    }
}
