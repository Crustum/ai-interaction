<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\RocketChat;

use Crustum\AiInteraction\Transport\Contract\RateLimited;
use Crustum\AiInteraction\Transport\Contract\TransportException;
use Psr\Http\Message\ResponseInterface;

/**
 * Rocket.Chat flood control the transport would not wait out.
 *
 * Carries the delay the server asked for so the caller can back off.
 * Short delays never reach this exception: the client sleeps through
 * them and retries, the way the wire expects.
 */
class RocketChatRateLimitedException extends RocketChatRequestException implements RateLimited, TransportException
{
    /**
     * @param string $message Failure message
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     * @param int $retryAfter Retry delay in seconds the server asked for
     */
    public function __construct(string $message, ResponseInterface $response, protected int $retryAfter)
    {
        parent::__construct($message, $response);
    }

    /**
     * Retry delay in seconds the server asked for.
     *
     * @return int
     */
    public function retryAfter(): int
    {
        return $this->retryAfter;
    }
}
