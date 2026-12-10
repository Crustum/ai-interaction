<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Teams;

use Cake\Cache\Cache;
use Cake\Chronos\Chronos;
use Cake\Http\Client;
use Cake\Log\Log;
use Cake\Utility\Hash;
use Closure;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Markdown;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Contract\RateLimit;
use Crustum\AiInteraction\Transport\Contract\SentRef;
use Crustum\AiInteraction\Transport\Contract\SupportsStatuses;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Contract\TransportInterface;
use Crustum\AiInteraction\Transport\Contract\UserRef;
use Crustum\AiInteraction\Transport\Http\HasHttpClientTrait;
use Crustum\AiInteraction\Transport\Http\HasRateLimitTrait;
use Crustum\AiInteraction\Transport\Teams\Format\AdaptiveCard;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Teams Bot Framework Connector client.
 *
 * Sends, edits, deletes, and types over the Connector REST API with a
 * Microsoft Entra client credentials token. Verification of the Bot
 * Framework bearer JWT, signing key rotation, service URL memory, and
 * rate-limit handling live here; account linking and setup stay with the
 * callers of this client.
 *
 * Options: `clientId`, `clientSecret`, `tenantId`, `connection`,
 * `serviceUrl`, `rateLimitWaitMax`.
 */
class TeamsClient implements TransportInterface, SupportsStatuses
{
    use HasHttpClientTrait;
    use HasRateLimitTrait;

    /**
    /**
     * Bot Framework OpenID configuration.
     *
     * @var string
     */
    public const string OPENID_CONFIGURATION = 'https://login.botframework.com/v1/.well-known/openidconfiguration';

    /**
     * Token issuer.
     *
     * @var string
     */
    public const string ISSUER = 'https://api.botframework.com';

    /**
     * Token scope.
     *
     * @var string
     */
    public const string SCOPE = 'https://api.botframework.com/.default';

    /**
     * Multi-tenant marker.
     *
     * @var string
     */
    public const string MULTI_TENANT = 'botframework.com';

    /**
     * Teams channel id.
     *
     * @var string
     */
    public const string CHANNEL = 'msteams';

    /**
     * Global service URL fallback.
     *
     * @var string
     */
    public const string GLOBAL_SERVICE_URL = 'https://smba.trafficmanager.net/teams/';

    /**
     * Clock skew in seconds.
     *
     * @var int
     */
    public const int CLOCK_SKEW = 300;

    /**
     * Signing keys TTL in seconds.
     *
     * @var int
     */
    public const int KEYS_TTL = 3600;

    /**
     * Signing keys refresh interval in seconds.
     *
     * @var int
     */
    public const int KEYS_REFRESH_INTERVAL = 300;

    /**
     * Service URL TTL in seconds.
     *
     * @var int
     */
    public const int SERVICE_URL_TTL = 2592000;

    /**
     * Thread separator.
     *
     * @var string
     */
    public const string THREAD_SEPARATOR = ';messageid=';

    /**
     * Mention pattern.
     *
     * @var string
     */
    public const string MENTION = '/<at id="([^"]+)">(.*?)<\/at>/s';

    /**
     * Request timeout in seconds.
     *
     * @var int
     */
    public const int API_TIMEOUT = 30;

    /**
     * Create a new Teams client.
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
     * Clear the shared cache.
     *
     * No-op when the store is not configured.
     *
     * @return void
     */
    public static function clearCache(): void
    {
        if (Cache::getConfig('ai_interaction') === null) {
            return;
        }

        Cache::clear('ai_interaction');
    }

    /**
     * Whether the bearer token verifies for the activity.
     *
     * @param string $token Bearer JWT
     * @param array<string, mixed> $payload Bot Framework activity
     * @return bool
     */
    public function verify(string $token, array $payload): bool
    {
        $clientId = $this->option('clientId');

        if ($token === '' || $clientId === '' || ($payload['channelId'] ?? null) !== static::CHANNEL) {
            return false;
        }

        if (!$this->allowsTenant($this->tenantOf($payload))) {
            return false;
        }

        $claims = $this->verifiedClaims($token, static::CHANNEL);
        $now = Chronos::now('UTC')->getTimestamp();

        if ($claims === null) {
            return false;
        }

        $lowered = array_change_key_case($claims);
        $serviceUrl = strtolower((string)($lowered['serviceurl'] ?? ''));
        $payloadServiceUrl = strtolower(rtrim((string)($payload['serviceUrl'] ?? ''), '/'));

        return ($claims['iss'] ?? null) === static::ISSUER
            && ($claims['aud'] ?? null) === $clientId
            && (int)($claims['exp'] ?? 0) + static::CLOCK_SKEW >= $now
            && (int)($claims['nbf'] ?? 0) - static::CLOCK_SKEW <= $now
            && rtrim($serviceUrl, '/') === $payloadServiceUrl;
    }

    /**
     * Tenant for the activity.
     *
     * @param array<string, mixed> $payload Bot Framework activity
     * @return string|null
     */
    public function tenantOf(array $payload): ?string
    {
        $tenant = Hash::get($payload, 'conversation.tenantId') ?? Hash::get($payload, 'channelData.tenant.id');

        return is_string($tenant) && $tenant !== '' ? $tenant : null;
    }

    /**
     * Whether the tenant is allowed.
     *
     * @param string|null $tenant Activity tenant
     * @return bool
     */
    public function allowsTenant(?string $tenant): bool
    {
        $configured = $this->tenant();

        return $configured === static::MULTI_TENANT || strtolower((string)$tenant) === strtolower($configured);
    }

    /**
     * Verified JWT claims.
     *
     * @param string $token Bearer JWT
     * @param string $channel Channel endorsement
     * @return array<string, mixed>|null
     */
    public function verifiedClaims(string $token, string $channel): ?array
    {
        $segments = explode('.', $token);

        if (count($segments) !== 3) {
            return null;
        }

        [$header, $payload, $signature] = $segments;
        $headers = json_decode(static::base64UrlDecode($header), true);
        $claims = json_decode(static::base64UrlDecode($payload), true);

        if (!is_array($headers) || !is_array($claims) || ($headers['alg'] ?? null) !== 'RS256') {
            return null;
        }

        $key = $this->signingKey((string)($headers['kid'] ?? ''), $channel);

        if ($key === null) {
            return null;
        }

        $valid = openssl_verify($header . '.' . $payload, static::base64UrlDecode($signature), $key, OPENSSL_ALGO_SHA256) === 1;

        return $valid ? $claims : null;
    }

    /**
     * Signing key for the key id.
     *
     * @param string $kid Key id
     * @param string $channel Channel endorsement
     * @return string|null
     */
    public function signingKey(string $kid, string $channel): ?string
    {
        $key = collection($this->signingKeys())
            ->filter(fn(mixed $item): bool => is_array($item) && ($item['kid'] ?? null) === $kid)
            ->first();

        if ($key === null && $this->refreshesSigningKeys()) {
            $key = collection($this->signingKeys())
                ->filter(fn(mixed $item): bool => is_array($item) && ($item['kid'] ?? null) === $kid)
                ->first();
        }

        $certificate = is_array($key) ? Hash::get($key, 'x5c.0') : null;
        $endorsements = is_array($key) ? Hash::get($key, 'endorsements') : null;

        if (!is_string($certificate) || !is_array($endorsements) || !in_array($channel, $endorsements, true)) {
            return null;
        }

        return "-----BEGIN CERTIFICATE-----\n" . chunk_split($certificate, 64, "\n") . "-----END CERTIFICATE-----\n";
    }

    /**
     * Signing keys.
     *
     * @return array<int, mixed>
     */
    public function signingKeys(): array
    {
        /** @var array<int, mixed> $keys */
        $keys = $this->rememberCached($this->signingKeysCacheKey(), static::KEYS_TTL, function (): array {
            $configuration = $this->get(static::OPENID_CONFIGURATION);
            $jwks = is_string($configuration['jwks_uri'] ?? null) ? $configuration['jwks_uri'] : '';

            if ($jwks === '') {
                return [];
            }

            $response = $this->get($jwks);
            $listed = $response['keys'] ?? [];

            return is_array($listed) ? array_values($listed) : [];
        });

        return $keys;
    }

    /**
     * Refresh the signing keys once per interval.
     *
     * @return bool
     */
    protected function refreshesSigningKeys(): bool
    {
        $key = $this->cacheKey('teams-signing-keys-refreshed', $this->option('connection'), static::OPENID_CONFIGURATION);

        if ($this->cached($key) !== null) {
            return false;
        }

        $this->putCached($key, true, static::KEYS_REFRESH_INTERVAL);
        $this->forgetCached($this->signingKeysCacheKey());

        return true;
    }

    /**
     * Signing keys cache key.
     *
     * @return string
     */
    protected function signingKeysCacheKey(): string
    {
        return $this->cacheKey('teams-signing-keys', $this->option('connection'), static::OPENID_CONFIGURATION);
    }

    /**
     * Send a message to a target.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Outbound message
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef
     */
    public function send(Target $target, OutboundMessage $message): SentRef
    {
        $result = $this->api('POST', $target, $this->activity($message));

        return new SentRef((string)($result['id'] ?? ''), $result);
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
        $this->api('PUT', $target, ['id' => $messageId, ...$this->activity($message)], $messageId);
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
        $this->api('DELETE', $target, [], $messageId);
    }

    /**
     * Update the thread status.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Status target
     * @param string|null $status Status text, null clears it
     * @return void
     */
    public function updateStatus(Target $target, ?string $status = null): void
    {
        if ($status === '' || $status === 'idle') {
            return;
        }

        $this->api('POST', $target, ['type' => 'typing']);
    }

    /**
     * Mention a user.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\UserRef|string $user Mentioned user
     * @return \Crustum\AiInteraction\Markdown
     */
    public function mention(UserRef|string $user): Markdown
    {
        $id = $user instanceof UserRef ? $user->id : $user;
        $name = $user instanceof UserRef ? $user->name ?? $id : $id;

        return new Markdown('<at id="' . htmlspecialchars($id, ENT_QUOTES) . '">' . htmlspecialchars($name, ENT_QUOTES) . '</at>');
    }

    /**
     * Send markdown as a first-class Teams message.
     *
     * Plain strings post as escaped plain text; markdown posts with
     * `textFormat: markdown` so Teams renders it.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $markdown Markdown source
     * @return \Crustum\AiInteraction\Transport\Contract\SentRef
     */
    public function sendMarkdown(Target $target, string $markdown): SentRef
    {
        $result = $this->api('POST', $target, $this->markdownActivity($markdown));

        return new SentRef((string)($result['id'] ?? ''), $result);
    }

    /**
     * Edit a previously sent message into markdown.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $messageId Platform message handle
     * @param string $markdown Replacement markdown source
     * @return void
     */
    public function editMarkdown(Target $target, string $messageId, string $markdown): void
    {
        $this->api('PUT', $target, ['id' => $messageId, ...$this->markdownActivity($markdown)], $messageId);
    }

    /**
     * Activity payload for the content.
     *
     * Plain strings post as escaped plain text. Use `sendMarkdown()`
     * when the text is already markdown.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\OutboundMessage $message Outbound message
     * @return array<string, mixed>
     */
    public function activity(OutboundMessage $message): array
    {
        if ($message->card instanceof Card) {
            return [
                'type' => 'message',
                'summary' => $message->card->fallbackText(),
                'attachments' => [['contentType' => AdaptiveCard::CONTENT_TYPE, 'content' => new AdaptiveCard()->render($message->card)]],
            ];
        }

        return $this->textActivity($message->text ?? '', false);
    }

    /**
     * Activity payload for markdown text.
     *
     * @param string $markdown Markdown source
     * @return array<string, mixed>
     */
    protected function markdownActivity(string $markdown): array
    {
        return $this->textActivity($markdown, true);
    }

    /**
     * Text activity with mention entities.
     *
     * @param string $text Message text
     * @param bool $markdown Whether the text is markdown
     * @return array<string, mixed>
     */
    protected function textActivity(string $text, bool $markdown): array
    {
        $entities = [];
        $rendered = (string)preg_replace_callback(static::MENTION, function (array $match) use (&$entities): string {
            $mention = '<at>' . $match[2] . '</at>';
            $entities[] = ['type' => 'mention', 'text' => $mention, 'mentioned' => ['id' => html_entity_decode($match[1]), 'name' => html_entity_decode($match[2])]];

            return $mention;
        }, $text);

        return array_filter([
            'type' => 'message',
            'textFormat' => $markdown ? 'markdown' : 'plain',
            'text' => $rendered,
            'entities' => $entities === [] ? null : $entities,
        ], fn(mixed $value): bool => $value !== null);
    }

    /**
     * Connector path for the target.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string|null $activityId Activity id
     * @return string
     */
    public function activitiesPath(Target $target, ?string $activityId = null): string
    {
        $conversation = $target->channelId . ($target->threadId === null ? '' : static::THREAD_SEPARATOR . $target->threadId);

        return 'v3/conversations/' . rawurlencode($conversation) . '/activities' . ($activityId === null ? '' : '/' . rawurlencode($activityId));
    }

    /**
     * Remember the service URL for the target.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $serviceUrl Conversation service URL
     * @return void
     */
    public function rememberServiceUrl(Target $target, string $serviceUrl): void
    {
        if ($serviceUrl !== '') {
            $this->putCached($this->serviceUrlCacheKey($target), $serviceUrl, static::SERVICE_URL_TTL);
        }
    }

    /**
     * Service URL for the target.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @return string
     */
    public function serviceUrl(Target $target): string
    {
        $serviceUrl = $this->cached($this->serviceUrlCacheKey($target));

        return rtrim(is_string($serviceUrl) ? $serviceUrl : (string)($this->options['serviceUrl'] ?? static::GLOBAL_SERVICE_URL), '/') . '/';
    }

    /**
     * Service URL cache key.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @return string
     */
    protected function serviceUrlCacheKey(Target $target): string
    {
        return $this->cacheKey('teams-service-url', $this->option('connection'), $this->option('clientId'), $target->channelId);
    }

    /**
     * Connector API call.
     *
     * @param string $method API method
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param array<string, mixed> $payload Activity payload
     * @param string|null $activityId Activity id
     * @param bool $retry Whether to retry once on 401
     * @return array<string, mixed>
     */
    public function api(string $method, Target $target, array $payload = [], ?string $activityId = null, bool $retry = true): array
    {
        $path = $this->activitiesPath($target, $activityId);
        $url = $this->serviceUrl($target) . $path;

        try {
            $response = $this->request($method, $url, $payload, $this->accessToken());
        } catch (TeamsRequestException $teamsRequestException) {
            if (!$retry || $teamsRequestException->response()->getStatusCode() !== 401) {
                throw $teamsRequestException;
            }

            $this->forgetCached($this->accessTokenCacheKey());

            return $this->api($method, $target, $payload, $activityId, false);
        }

        /** @var array<string, mixed>|null $result */
        $result = json_decode((string)$response->getBody(), true);

        return is_array($result) ? $result : [];
    }

    /**
     * Connector API request with rate-limit handling.
     *
     * @param string $method API method
     * @param string $url Request URL
     * @param array<string, mixed> $payload Activity payload
     * @param string $token Access token
     * @param bool $retry Whether to wait out rate limits once
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function request(string $method, string $url, array $payload, string $token, bool $retry = true): ResponseInterface
    {
        $retried = false;

        while (true) {
            try {
                $response = match ($method) {
                    'GET' => $this->http()->get($url, [], ['headers' => ['Authorization' => 'Bearer ' . $token], 'timeout' => static::API_TIMEOUT]),
                    'POST' => $this->http()->post($url, $payload === [] ? [] : (string)json_encode($payload), ['headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'], 'timeout' => static::API_TIMEOUT]),
                    'PUT' => $this->http()->put($url, $payload === [] ? [] : (string)json_encode($payload), ['headers' => ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'], 'timeout' => static::API_TIMEOUT]),
                    'DELETE' => $this->http()->delete($url, [], ['headers' => ['Authorization' => 'Bearer ' . $token], 'timeout' => static::API_TIMEOUT]),
                    default => throw new TeamsException(__d('crustum/ai_interaction', 'Teams API call [{0} {1}] uses an unsupported method.', $method, $url)),
                };
            } catch (ClientExceptionInterface $exception) {
                throw new TeamsException(__d('crustum/ai_interaction', 'Teams API call [{0} {1}] failed: {2}', $method, $url, $exception->getMessage()), (int)$exception->getCode(), $exception);
            }

            if ($response->getStatusCode() < 400) {
                return $response;
            }

            $exception = $this->rejected($method, $url, $response);

            if ($retry && !$retried && $exception instanceof RateLimitedException && $this->shouldWait($exception)) {
                $retried = true;

                Log::warning(sprintf('Teams rate limit hit [%s %s], waiting %d seconds before retrying.', $method, $url, $exception->retryAfter()));

                sleep($exception->retryAfter());

                continue;
            }

            throw $exception;
        }
    }

    /**
     * Entra access token.
     *
     * @return string
     */
    public function accessToken(): string
    {
        $key = $this->accessTokenCacheKey();
        $cached = $this->cached($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $response = $this->http()->post(
                'https://login.microsoftonline.com/' . rawurlencode($this->tenant()) . '/oauth2/v2.0/token',
                http_build_query([
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->option('clientId'),
                    'client_secret' => $this->option('clientSecret'),
                    'scope' => static::SCOPE,
                ]),
                ['headers' => ['Content-Type' => 'application/x-www-form-urlencoded'], 'timeout' => static::API_TIMEOUT],
            );
        } catch (ClientExceptionInterface $clientException) {
            throw new TeamsException(__d('crustum/ai_interaction', 'Microsoft Entra did not issue a Teams bot token: {0}', $clientException->getMessage()), (int)$clientException->getCode(), $clientException);
        }

        $decoded = json_decode((string)$response->getBody(), true);

        if (!is_array($decoded)) {
            throw new TeamsException(__d('crustum/ai_interaction', 'Microsoft Entra did not issue a Teams bot token.'));
        }

        if ($response->getStatusCode() >= 400) {
            throw new TeamsRequestException(__d(
                'crustum/ai_interaction',
                'Microsoft Entra did not issue a Teams bot token, status [{0}] and error [{1}]. Check the [clientId], [clientSecret], and [tenantId] connection options.',
                $response->getStatusCode(),
                (string)($decoded['error'] ?? 'unknown error'),
            ), $response);
        }

        $token = (string)($decoded['access_token'] ?? '');

        if ($token === '') {
            throw new TeamsException(__d('crustum/ai_interaction', 'Microsoft Entra did not issue a Teams bot token.'));
        }

        $expires = (int)($decoded['expires_in'] ?? 3600);
        $this->putCached($key, $token, max(60, $expires - static::CLOCK_SKEW));

        return $token;
    }

    /**
     * Access token cache key.
     *
     * @return string
     */
    protected function accessTokenCacheKey(): string
    {
        return $this->cacheKey('teams-token', $this->option('connection'), $this->option('clientId'), $this->tenant());
    }

    /**
     * Configured tenant.
     *
     * @return string
     */
    public function tenant(): string
    {
        $tenant = $this->option('tenantId');

        return $tenant === '' ? static::MULTI_TENANT : $tenant;
    }

    /**
     * Rejected request exception.
     *
     * @param string $method API method
     * @param string $url Request URL
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return \Crustum\AiInteraction\Transport\Teams\TeamsRequestException
     */
    protected function rejected(string $method, string $url, ResponseInterface $response): TeamsRequestException
    {
        /** @var mixed $decoded */
        $decoded = json_decode((string)$response->getBody(), true);
        $result = is_array($decoded) ? $decoded : [];

        return $this->requestFailed(__d(
            'crustum/ai_interaction',
            'Teams API call [{0} {1}] failed with status [{2}] and error [{3}].',
            $method,
            str_replace($this->serviceUrl(new Target('')), '', $url),
            $response->getStatusCode(),
            (string)(Hash::get($result, 'error.message') ?? $result['error'] ?? 'unknown error'),
        ), $response);
    }

    /**
     * Failed request exception with rate-limit detection.
     *
     * @param string $message Failure message
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return \Crustum\AiInteraction\Transport\Teams\TeamsRequestException
     */
    protected function requestFailed(string $message, ResponseInterface $response): TeamsRequestException
    {
        $delay = $this->rateLimitDelay($response);

        return $delay === null
            ? new TeamsRequestException($message, $response)
            : new RateLimitedException($message, $response, $delay);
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
     * Decoded JSON GET.
     *
     * @param string $url Request URL
     * @return array<string, mixed>
     */
    protected function get(string $url): array
    {
        try {
            $response = $this->http()->get($url, [], ['timeout' => static::API_TIMEOUT]);
        } catch (ClientExceptionInterface $clientException) {
            throw new TeamsException(__d('crustum/ai_interaction', 'Teams API call [GET {0}] failed: {1}', $url, $clientException->getMessage()), (int)$clientException->getCode(), $clientException);
        }

        if ($response->getStatusCode() >= 400) {
            throw $this->rejected('GET', $url, $response);
        }

        /** @var array<string, mixed>|null $result */
        $result = json_decode((string)$response->getBody(), true);

        return is_array($result) ? $result : [];
    }

    /**
     * Base64 URL decode.
     *
     * @param string $value Encoded value
     * @return string
     */
    protected static function base64UrlDecode(string $value): string
    {
        return (string)base64_decode(strtr($value, '-_', '+/'), true);
    }

    /**
     * Cache store name, null disables caching.
     *
     * Caching is opt-in: pass a store name to enable.
     *
     * @return ?string
     */
    protected function cacheStore(): ?string
    {
        if (!array_key_exists('cacheStore', $this->options)) {
            return null;
        }

        $store = $this->options['cacheStore'];

        if ($store === false || $store === null) {
            return null;
        }

        return (string)$store;
    }

    /**
     * Cache key.
     *
     * @param string $prefix Key prefix
     * @param string ...$parts Key parts
     * @return string
     */
    protected function cacheKey(string $prefix, string ...$parts): string
    {
        return 'ai_interaction:' . $prefix . ':' . hash('sha256', implode(':', array_map(rawurlencode(...), $parts)));
    }

    /**
     * Shared cache pool, null when caching is disabled or unconfigured.
     *
     * @return ?\Psr\SimpleCache\CacheInterface
     */
    protected function cachePool(): ?CacheInterface
    {
        $store = $this->cacheStore();

        if ($store === null || Cache::getConfig($store) === null) {
            return null;
        }

        return Cache::pool($store);
    }

    /**
     * Cached value.
     *
     * @param string $key Cache key
     * @return mixed
     */
    protected function cached(string $key): mixed
    {
        return $this->cachePool()?->get($key);
    }

    /**
     * Remembered cache value.
     *
     * @template T
     * @param string $key Cache key
     * @param int $ttl Time to live in seconds
     * @param \Closure(): T $callback Value callback
     * @return T
     */
    protected function rememberCached(string $key, int $ttl, Closure $callback): mixed
    {
        $pool = $this->cachePool();

        if (!$pool instanceof CacheInterface) {
            return $callback();
        }

        $value = $pool->get($key);

        if ($value !== null) {
            return $value;
        }

        $value = $callback();
        $pool->set($key, $value, $ttl);

        return $value;
    }

    /**
     * Cache a value.
     *
     * @param string $key Cache key
     * @param mixed $value Cached value
     * @param int $ttl Time to live in seconds
     * @return void
     */
    protected function putCached(string $key, mixed $value, int $ttl): void
    {
        $this->cachePool()?->set($key, $value, $ttl);
    }

    /**
     * Forget cached keys.
     *
     * @param string ...$keys Cache keys
     * @return void
     */
    protected function forgetCached(string ...$keys): void
    {
        $pool = $this->cachePool();

        if (!$pool instanceof CacheInterface) {
            return;
        }

        foreach ($keys as $key) {
            $pool->delete($key);
        }
    }

    /**
     * Neutral envelope target for the payload.
     *
     * @param array<string, mixed> $payload Bot Framework activity
     * @return \Crustum\AiInteraction\Transport\Contract\Target
     */
    public function target(array $payload): Target
    {
        $conversation = (string)Hash::get($payload, 'conversation.id', '');

        if (str_contains($conversation, ';messageid=')) {
            [$channel, $root] = explode(';messageid=', $conversation, 2);

            return new Target($channel, $root === '' ? null : $root, Hash::get($payload, 'conversation.conversationType') === 'personal');
        }

        return new Target($conversation, null, Hash::get($payload, 'conversation.conversationType') === 'personal');
    }

    /**
     * Neutral user reference for the payload.
     *
     * @param array<string, mixed> $payload Bot Framework activity
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef
     */
    public function userRef(array $payload): UserRef
    {
        /** @var array<string, mixed> $from */
        $from = is_array($payload['from'] ?? null) ? $payload['from'] : [];
        $id = (string)($from['id'] ?? '');
        $recipient = (string)Hash::get($payload, 'recipient.id', '');

        return new UserRef(
            id: (string)($from['aadObjectId'] ?? $id),
            name: isset($from['name']) ? (string)$from['name'] : null,
            isBot: str_starts_with($id, '28:') || ($from['role'] ?? null) === 'bot',
            isSelf: $id !== '' && $id === $recipient,
        );
    }
}
