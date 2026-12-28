<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Slack;

use Crustum\AiInteraction\Transport\Contract\RateLimited;

/**
 * Slack rate limit the transport would not wait out.
 *
 * Carries the delay Slack asked for so the caller can back off. Short
 * delays never reach this exception: the client sleeps through them and
 * retries, the way the wire expects.
 */
class SlackRateLimitedException extends SlackException implements RateLimited
{
    /**
     * @param string $message Failure message
     * @param int $retryAfter Retry delay in seconds Slack asked for
     */
    public function __construct(string $message, private readonly int $retryAfter)
    {
        parent::__construct($message);
    }

    /**
     * Retry delay in seconds Slack asked for.
     *
     * @return int
     */
    public function retryAfter(): int
    {
        return $this->retryAfter;
    }
}
