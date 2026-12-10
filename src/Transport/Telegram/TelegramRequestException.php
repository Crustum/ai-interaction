<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Telegram;

use Psr\Http\Message\ResponseInterface;

/**
 * Telegram request the Bot API refused.
 */
class TelegramRequestException extends TelegramException
{
    /**
     * Create a new request exception.
     *
     * @param string $message Failure message with the token already scrubbed
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     */
    public function __construct(string $message, protected ResponseInterface $response)
    {
        parent::__construct($message);
    }

    /**
     * Platform response.
     *
     * @return \Psr\Http\Message\ResponseInterface
     */
    public function response(): ResponseInterface
    {
        return $this->response;
    }
}
