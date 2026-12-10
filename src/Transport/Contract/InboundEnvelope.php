<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

/**
 * Neutral inbound envelope.
 *
 * One shape for webhook payloads and pull envelopes (long-poll, socket, DDP).
 * No Thread, no RemoteState, no ConversationStore.
 */
final readonly class InboundEnvelope
{
    /**
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Where the message arrived.
     * @param \Crustum\AiInteraction\Transport\Contract\UserRef $user Sender.
     * @param string $text Plain text for the agent (platform markup already parsed).
     * @param string $raw Raw text before parsing.
     * @param ?string $eventId Platform event id (update_id, event_id, message ts).
     * @param ?float $sentAt Unix timestamp, null when unknown.
     * @param ?float $editedAt Edit timestamp, null when not edited.
     * @param bool $isMention Whether the bot was mentioned.
     * @param bool $isDirectMessage Whether the message is direct.
     * @param list<\Crustum\AiInteraction\Transport\Contract\AttachmentRef> $attachments Inbound attachments.
     * @param array<string, mixed> $rawPayload Raw platform payload for debugging.
     * @param array{actionId: string, value: string|null, messageId: string|null}|null $action Card action data.
     * @param array{emoji: string, added: bool, messageId: string|null}|null $reaction Reaction data.
     */
    public function __construct(
        public Target $target,
        public UserRef $user,
        public string $text,
        public string $raw = '',
        public ?string $eventId = null,
        public ?float $sentAt = null,
        public ?float $editedAt = null,
        public bool $isMention = false,
        public bool $isDirectMessage = false,
        public array $attachments = [],
        public array $rawPayload = [],
        public ?array $action = null,
        public ?array $reaction = null,
    ) {
    }
}
