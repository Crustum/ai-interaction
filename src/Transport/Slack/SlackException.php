<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Slack;

use Crustum\AiInteraction\Transport\Contract\TransportException;
use RuntimeException;

/**
 * Slack transport failure.
 *
 * Thrown when the Slack Web API refuses a call or answers with something
 * that is not a Slack response. Rate limits surface as
 * {@see \Crustum\AiInteraction\Transport\Slack\SlackRateLimitedException},
 * oversized cards as the shared card exception.
 */
class SlackException extends RuntimeException implements TransportException
{
}
