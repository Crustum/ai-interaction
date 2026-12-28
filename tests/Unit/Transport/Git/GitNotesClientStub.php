<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Git;

use Closure;
use Crustum\AiInteraction\Transport\Contract\TransportException;
use Crustum\AiInteraction\Transport\Contract\UserRef;
use Crustum\AiInteraction\Transport\Git\GitNotesClientTrait;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Trait harness with options and base URL.
 */
class GitNotesClientStub
{
    use GitNotesClientTrait;

    /**
     * Request timeout in seconds.
     *
     * @var int
     */
    public const int API_TIMEOUT = 30;

    /**
     * @param array<string, mixed> $options Client options
     */
    public function __construct(protected array $options = [], protected int $rateLimitWaitMax = 5)
    {
    }

    /**
     * Whether the response rejects long messages.
     *
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return bool
     */
    protected static function isTooLong(ResponseInterface $response): bool
    {
        return false;
    }

    /**
     * Platform label for API error messages.
     *
     * @return string
     */
    protected function apiLabel(): string
    {
        return 'Stub';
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
        return new StubTransportException($method . ' ' . $path . ': ' . $exception->getMessage(), $exception->getCode(), $exception);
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
        return new StubTransportException($message);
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
        return new StubTransportException($message . ' retry in ' . $retryAfter);
    }

    /**
     * Retry delay for the platform response.
     *
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @return ?int
     */
    public function rateLimitDelay(ResponseInterface $response): ?int
    {
        return null;
    }

    /**
     * Base API URL.
     *
     * @return string
     */
    protected function baseUrl(): string
    {
        return (string)($this->options['base'] ?? 'https://example.com');
    }

    /**
     * Neutral user reference.
     *
     * @param array<string, mixed> $data Transport user data
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef
     */
    public function userRef(array $data): UserRef
    {
        return new UserRef(id: (string)($data['id'] ?? ''));
    }

    /**
     * Whether the text mentions the bot.
     *
     * @param string $text Message text
     * @return bool
     */
    public function isMention(string $text): bool
    {
        return str_contains($text, '@bot');
    }

    /**
     * Raw user data for the history envelope.
     *
     * @param array<string, mixed> $payload Stored note payload
     * @return array<string, mixed>
     */
    protected function envelopeUserData(array $payload): array
    {
        return is_array($payload['user'] ?? null) ? $payload['user'] : [];
    }

    /**
     * Whether the failure is a missing resource.
     *
     * @param \Throwable $exception Request failure
     * @return bool
     */
    protected function isMissingResponse(Throwable $exception): bool
    {
        return false;
    }

    /**
     * Exposed URL helper.
     *
     * @param string $path API path
     * @return string
     */
    public function exposedUrl(string $path): string
    {
        return $this->url($path);
    }

    /**
     * Exposed option helper.
     *
     * @param string $key Option key
     * @return string
     */
    public function exposedOption(string $key): string
    {
        return $this->option($key);
    }

    /**
     * Exposed cached helper.
     *
     * @param string $key Cache key
     * @return mixed
     */
    public function exposedCached(string $key): mixed
    {
        return $this->cached($key);
    }

    /**
     * Exposed remember helper.
     *
     * @param string $key Cache key
     * @param int $ttl Time to live
     * @param \Closure(): mixed $callback Value callback
     * @return mixed
     */
    public function exposedRemember(string $key, int $ttl, Closure $callback): mixed
    {
        return $this->rememberCached($key, $ttl, $callback);
    }

    /**
     * Exposed put helper.
     *
     * @param string $key Cache key
     * @param mixed $value Cached value
     * @param int $ttl Time to live
     * @return void
     */
    public function exposedPut(string $key, mixed $value, int $ttl): void
    {
        $this->putCached($key, $value, $ttl);
    }

    /**
     * Exposed forget helper.
     *
     * @param string ...$keys Cache keys
     * @return void
     */
    public function exposedForget(string ...$keys): void
    {
        $this->forgetCached(...$keys);
    }

    /**
     * Exposed cache key helper.
     *
     * @param string $prefix Key prefix
     * @param string ...$parts Key parts
     * @return string
     */
    public function exposedKey(string $prefix, string ...$parts): string
    {
        return $this->cacheKey($prefix, ...$parts);
    }
}
