<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\RocketChat;

use Crustum\AiInteraction\Transport\Contract\TransportException;
use Psr\Http\Message\ResponseInterface;

/**
 * Rocket.Chat request the server refused.
 */
class RocketChatRequestException extends RocketChatException implements TransportException
{
    /**
     * Create a new request exception.
     *
     * @param string $message Failure message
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
