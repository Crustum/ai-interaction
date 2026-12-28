<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\GitLab;

use Crustum\AiInteraction\Transport\Contract\TransportException;
use Psr\Http\Message\ResponseInterface;

/**
 * Failed GitLab API request.
 */
class GitLabRequestException extends GitLabException implements TransportException
{
    /**
     * Create a new failed GitLab request exception.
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
