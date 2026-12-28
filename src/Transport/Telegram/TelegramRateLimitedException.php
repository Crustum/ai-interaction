<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Telegram;

use Crustum\AiInteraction\Transport\Contract\RateLimited;
use Crustum\AiInteraction\Transport\Contract\TransportException;
use Psr\Http\Message\ResponseInterface;

/**
 * Telegram flood limit the client did not wait out inline.
 */
class TelegramRateLimitedException extends TelegramRequestException implements RateLimited, TransportException
{
    /**
     * Create a new rate limit exception.
     *
     * @param string $message Failure message with the token already scrubbed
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
