<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Http;

use Crustum\AiInteraction\Transport\Http\HasRateLimitTrait;
use Throwable;

/**
 * Harness exposing the wait decision.
 */
class RateLimitHarness
{
    use HasRateLimitTrait;

    /**
     * @param int $rateLimitWaitMax Maximum inline wait in seconds
     */
    public function __construct(protected int $rateLimitWaitMax = 5)
    {
    }

    /**
     * Exposed wait decision.
     *
     * @param \Throwable $exception Request failure
     * @return bool
     */
    public function exposedShouldWait(Throwable $exception): bool
    {
        return $this->shouldWait($exception);
    }
}
