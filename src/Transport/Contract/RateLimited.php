<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Transport rate limit with a retry delay.
 *
 * Implemented by platform flood refusals so hosts can back off without
 * naming each platform. Short delays never reach callers as exceptions:
 * each client sleeps through them inline and retries once.
 */
interface RateLimited
{
    /**
     * Retry delay in seconds the platform asked for.
     *
     * @return int
     */
    public function retryAfter(): int;
}
