<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Git;

use Cake\Cache\Cache;
use Cake\Chronos\Chronos;
use Closure;
use Crustum\AiInteraction\Card\InvalidCardException;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Contract\RateLimited;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Contract\TransportException;
use Crustum\AiInteraction\Transport\Contract\UserRef;
use Crustum\AiInteraction\Transport\Http\HasHttpClientTrait;
use Crustum\AiInteraction\Transport\Http\HasRateLimitTrait;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * Shared git hosting client infrastructure.
 *
 * Cache is shared Cake cache. Auth, paths, envelopes and rate-limit
 * mapping stay in the clients because App JWT versus PRIVATE-TOKEN differ.
 */
trait GitNotesClientTrait
{
    use HasHttpClientTrait;
    use HasRateLimitTrait;

    /**
     * Platform label for API error messages.
     *
     * @return string
     */
    abstract protected function apiLabel(): string;

    /**
     * API error for a failed HTTP attempt.
     *
     * @param \Psr\Http\Client\ClientExceptionInterface $exception HTTP failure
     * @param string $method API method
     * @param string $path API path
     * @return \Crustum\AiInteraction\Transport\Contract\TransportException
     */
    abstract protected function wrapClientException(ClientExceptionInterface $exception, string $method, string $path): TransportException;

    /**
     * Request exception for a rejected call.
     *
     * @param string $message Failure message
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return \Crustum\AiInteraction\Transport\Contract\TransportException
     */
    abstract protected function newRequestException(string $message, ResponseInterface $response): TransportException;

    /**
     * Rate limited exception for a rejected call.
     *
     * @param string $message Failure message
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @param int $retryAfter Retry delay in seconds
     * @return \Crustum\AiInteraction\Transport\Contract\TransportException
     */
    abstract protected function newRateLimitedException(string $message, ResponseInterface $response, int $retryAfter): TransportException;

    /**
     * Retry delay for the platform response.
     *
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return ?int
     */
    abstract public function rateLimitDelay(ResponseInterface $response): ?int;

    /**
     * Whether the response rejects long messages.
     *
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return bool
     */
    abstract protected static function isTooLong(ResponseInterface $response): bool;

    /**
     * Neutral user reference.
     *
     * @param array<string, mixed> $data Transport user data
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef
     */
    abstract public function userRef(array $data): UserRef;

    /**
     * Whether the text mentions the bot.
     *
     * @param string $text Message text
     * @return bool
     */
    abstract public function isMention(string $text): bool;

    /**
     * Raw user data for the history envelope.
     *
     * @param array<string, mixed> $payload Stored note payload
     * @return array<string, mixed>
     */
    abstract protected function envelopeUserData(array $payload): array;

    /**
     * Whether the failure is a missing resource.
     *
     * @param \Throwable $exception Request failure
     * @return bool
     */
    abstract protected function isMissingResponse(Throwable $exception): bool;

    /**
     * Mention a user by login.
     *
     * @param string $login Git hosting login
     * @return string
     */
    public function mention(string $login): string
    {
        return '@' . ltrim($login, '@');
    }

    /**
     * Message timestamp as a Unix timestamp.
     *
     * @param string $timestamp ISO timestamp
     * @return float
     */
    public function timestamp(string $timestamp): float
    {
        return (float)Chronos::parse($timestamp === '' ? 'now' : $timestamp, 'UTC')->getTimestamp();
    }

    /**
     * API request with rate-limit handling.
     *
     * The client supplies one HTTP attempt; the retry loop, long-message
     * rejection, and rate-limit wait stay here.
     *
     * @param string $method API method
     * @param string $path API path
     * @param bool $retry Whether to wait out rate limits once
     * @param callable(): \Psr\Http\Message\ResponseInterface $attempt Single HTTP attempt
     * @return \Psr\Http\Message\ResponseInterface
     */
    protected function executeRequest(string $method, string $path, bool $retry, callable $attempt): ResponseInterface
    {
        $retried = false;

        while (true) {
            try {
                $response = $attempt();
            } catch (ClientExceptionInterface $exception) {
                throw $this->wrapClientException($exception, $method, $path);
            }

            if ($response->getStatusCode() < 400) {
                return $response;
            }

            if (static::isTooLong($response)) {
                throw new InvalidCardException(__d('crustum/ai_interaction', '{0} API call [{1} {2}] rejected the message as too long.', $this->apiLabel(), $method, $path));
            }

            $exception = $this->rejected($method, $path, $response);

            if ($retry && !$retried && $exception instanceof RateLimited && $this->shouldWait($exception)) {
                $retried = true;

                $this->logRateLimitWait($method, $path, $exception->retryAfter());
                sleep($exception->retryAfter());

                continue;
            }

            throw $exception;
        }
    }

    /**
     * Rejected request exception.
     *
     * @param string $method API method
     * @param string $path API path
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return \Crustum\AiInteraction\Transport\Contract\TransportException
     */
    protected function rejected(string $method, string $path, ResponseInterface $response): TransportException
    {
        /** @var array<string, mixed>|null $result */
        $result = json_decode((string)$response->getBody(), true);

        return $this->requestFailed(__d(
            'crustum/ai_interaction',
            '{0} API call [{1} {2}] failed with status [{3}] and error [{4}].',
            $this->apiLabel(),
            $method,
            $path,
            $response->getStatusCode(),
            is_array($result) ? ($result['message'] ?? __d('crustum/ai_interaction', 'unknown error')) : __d('crustum/ai_interaction', 'unknown error'),
        ), $response);
    }

    /**
     * Failed request exception with rate-limit detection.
     *
     * @param string $message Failure message
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return \Crustum\AiInteraction\Transport\Contract\TransportException
     */
    protected function requestFailed(string $message, ResponseInterface $response): TransportException
    {
        $delay = $this->rateLimitDelay($response);

        return $delay === null
            ? $this->newRequestException($message, $response)
            : $this->newRateLimitedException($message, $response, $delay);
    }

    /**
     * Rate-limit wait note.
     *
     * Silent by default; clients with observability override it.
     *
     * @param string $method API method
     * @param string $path API path
     * @param int $retryAfter Retry delay in seconds
     * @return void
     */
    protected function logRateLimitWait(string $method, string $path, int $retryAfter): void
    {
    }

    /**
     * History envelope for the stored note.
     *
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Thread target
     * @param array<string, mixed> $payload Stored note payload
     * @param string $id Message id
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope
     */
    protected function historyEnvelope(Target $target, array $payload, string $id): InboundEnvelope
    {
        $text = (string)($payload['body'] ?? '');
        $createdAt = (string)($payload['created_at'] ?? '');
        $updatedAt = (string)($payload['updated_at'] ?? '');

        return new InboundEnvelope(
            target: $target,
            user: $this->userRef($this->envelopeUserData($payload)),
            text: $text,
            raw: $text,
            eventId: $id,
            sentAt: $createdAt === '' ? null : $this->timestamp($createdAt),
            editedAt: $updatedAt === '' || $updatedAt === $createdAt ? null : $this->timestamp($updatedAt),
            isMention: $this->isMention($text),
            rawPayload: $payload,
        );
    }

    /**
     * API result, tolerating a missing resource.
     *
     * @param callable(): array<string, mixed> $fetch API fetch
     * @return array<string, mixed>
     */
    protected function findResource(callable $fetch): array
    {
        try {
            return $fetch();
        } catch (TransportException $transportException) {
            if ($this->isMissingResponse($transportException)) {
                return [];
            }

            throw $transportException;
        }
    }

    /**
     * API URL for the path.
     *
     * @param string $path API path
     * @return string
     */
    protected function url(string $path): string
    {
        return rtrim($this->baseUrl(), '/') . '/' . ltrim($path, '/');
    }

    /**
     * Base API URL for the client.
     *
     * @return string
     */
    abstract protected function baseUrl(): string;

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
     * Cache key.
     *
     * @param string $prefix Key prefix
     * @param string ...$parts Key parts
     * @return string
     */
    protected function cacheKey(string $prefix, string ...$parts): string
    {
        return "ai_interaction:{$prefix}:" . hash('sha256', implode(':', array_map(rawurlencode(...), $parts)));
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
     * @param string $key Cache key
     * @param int $ttl Time to live in seconds
     * @param \Closure(): mixed $callback Value callback
     * @return mixed
     */
    protected function rememberCached(string $key, int $ttl, Closure $callback): mixed
    {
        $pool = $this->cachePool();

        if ($pool === null) {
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
     * Forget cached keys.
     *
     * @param string ...$keys Cache keys
     * @return void
     */
    protected function forgetCached(string ...$keys): void
    {
        $pool = $this->cachePool();

        if ($pool === null) {
            return;
        }

        foreach ($keys as $key) {
            $pool->delete($key);
        }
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
}
