<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Telegram;

use Crustum\AiInteraction\Transport\Contract\TransportException;
use RuntimeException;

/**
 * Telegram transport failure.
 *
 * Never carries the bot token: the client scrubs it from every message.
 */
class TelegramException extends RuntimeException implements TransportException
{
}
