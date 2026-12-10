<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Http;

use Crustum\AiInteraction\Transport\Contract\RateLimited;
use RuntimeException;

/**
 * Rate limited failure stub.
 */
class RateLimitStub extends RuntimeException implements RateLimited
{
    /**
     * @param int $retryAfter Retry delay in seconds
     */
    public function __construct(private readonly int $retryAfter)
    {
        parent::__construct('rate limited');
    }

    /**
     * Retry delay in seconds.
     *
     * @return int
     */
    public function retryAfter(): int
    {
        return $this->retryAfter;
    }
}
