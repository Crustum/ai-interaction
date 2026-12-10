<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Http;

use Crustum\AiInteraction\Transport\Contract\RateLimit;
use Crustum\AiInteraction\Transport\Contract\RateLimited;
use Throwable;

/**
 * Shared rate-limit wait decision.
 *
 * Assumes `protected int $rateLimitWaitMax` on the user. Exception mapping
 * stays per-transport; this only answers whether the wait fits inline.
 */
trait HasRateLimitTrait
{
    /**
     * Whether the failure waits out inline and retries once.
     *
     * @param \Throwable $exception Request failure
     * @return bool
     */
    protected function shouldWait(Throwable $exception): bool
    {
        return $exception instanceof RateLimited
            && RateLimit::waitsOut($exception->retryAfter(), $this->rateLimitWaitMax);
    }
}
