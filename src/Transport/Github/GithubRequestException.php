<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Github;

use Crustum\AiInteraction\Transport\Contract\TransportException;
use Psr\Http\Message\ResponseInterface;

/**
 * Failed GitHub API request.
 */
class GithubRequestException extends GithubException implements TransportException
{
    /**
     * Create a new failed GitHub request exception.
     *
     * @param string $message Exception message
     * @param \Psr\Http\Message\ResponseInterface $response Platform response
     */
    public function __construct(string $message, protected ResponseInterface $response)
    {
        parent::__construct($message, $response->getStatusCode());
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
