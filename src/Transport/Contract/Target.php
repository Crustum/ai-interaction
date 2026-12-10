<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Neutral target locator.
 *
 * Channel is the platform address (channel, chat, room, repository).
 * Thread is the optional sub-scope (thread_ts, message_thread_id, issue number).
 * Panifex maps threadId to null; Dialog fills it.
 */
final readonly class Target
{
    /**
     * @param string $channelId Platform channel, chat, room or repository id.
     * @param ?string $threadId Optional thread scope, null when the platform has none.
     * @param bool $directMessage Whether the target is a direct message.
     */
    public function __construct(
        public string $channelId,
        public ?string $threadId = null,
        public bool $directMessage = false,
    ) {
    }

    /**
     * Target data.
     *
     * @return array{channelId: string, threadId: string|null, directMessage: bool}
     */
    public function toArray(): array
    {
        return [
            'channelId' => $this->channelId,
            'threadId' => $this->threadId,
            'directMessage' => $this->directMessage,
        ];
    }
}
