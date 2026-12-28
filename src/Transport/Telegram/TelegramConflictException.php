<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Telegram;

/**
 * Another process is already polling this bot.
 *
 * Telegram hands each update to exactly one poller, so a 409 means another
 * session (or another poll loop) is already polling this bot. Preserved from
 * the Panifex Bot API client.
 */
class TelegramConflictException extends TelegramRequestException
{
}
