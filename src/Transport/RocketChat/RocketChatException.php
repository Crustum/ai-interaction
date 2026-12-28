<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\RocketChat;

use Crustum\AiInteraction\Transport\Contract\TransportException;
use RuntimeException;

/**
 * Rocket.Chat transport failure.
 *
 * Thrown when Rocket.Chat refuses a call or answers with something
 * that is not a Rocket.Chat response. Refusals with a platform response
 * surface as {@see \Crustum\AiInteraction\Transport\RocketChat\RocketChatRequestException},
 * short floods the client would not wait out as
 * {@see \Crustum\AiInteraction\Transport\RocketChat\RocketChatRateLimitedException}.
 */
class RocketChatException extends RuntimeException implements TransportException
{
}
