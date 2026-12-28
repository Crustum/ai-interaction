<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Rate-limit helper.
 *
 * Single place for the Retry-After rule every transport reuses:
 * honor small delays inline, surface larger ones to the caller.
 * Per-platform detection (`rateLimitDelay`) stays in each client.
 */
final class RateLimit
{
    /**
     * Fallback retry delay in seconds.
     *
     * @var int
     */
    public const int FALLBACK = 60;

    /**
     * Maximum delay in seconds a transport waits inline.
     *
     * @var int
     */
    public const int INLINE_MAX = 5;

    /**
     * Whether the delay can be waited out inline.
     *
     * @param ?int $delay Retry delay in seconds, null when not rate limited.
     * @param int $max Maximum inline delay.
     * @return bool
     */
    public static function waitsOut(?int $delay, int $max = self::INLINE_MAX): bool
    {
        return $delay !== null && $delay <= $max;
    }

    /**
     * Retry delay from a Retry-After header value.
     *
     * @param string $header Retry-After header value.
     * @return ?int
     */
    public static function fromHeader(string $header): ?int
    {
        return is_numeric($header) ? max(0, (int)$header) : null;
    }
}
