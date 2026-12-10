<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\GitLab;

use Crustum\AiInteraction\Transport\Contract\RateLimited;
use Crustum\AiInteraction\Transport\Contract\TransportException;
use Psr\Http\Message\ResponseInterface;

/**
 * Rate limited GitLab API request.
 */
class RateLimitedException extends GitLabRequestException implements RateLimited, TransportException
{
    /**
     * Create a new rate limited exception.
     *
     * @param string $message Exception message
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @param int $retryAfter Seconds to wait before retrying
     */
    public function __construct(string $message, ResponseInterface $response, protected int $retryAfter)
    {
        parent::__construct($message, $response);
    }

    /**
     * Seconds to wait before retrying.
     *
     * @return int
     */
    public function retryAfter(): int
    {
        return $this->retryAfter;
    }
}
