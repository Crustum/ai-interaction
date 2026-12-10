<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

use Crustum\AiInteraction\Card\Card;

/**
 * Neutral outbound message.
 *
 * Text plus optional cards and attachments. The per-platform Format layer
 * renders cards; this DTO never holds platform payload.
 */
final readonly class OutboundMessage
{
    /**
     * @param ?string $text Plain or markdown text.
     * @param ?\Crustum\AiInteraction\Card\Card $card Rich card, if any.
     * @param list<\Crustum\AiInteraction\Transport\Contract\OutboundAttachment> $attachments Outbound attachments.
     * @param ?\Crustum\AiInteraction\Transport\Contract\UserRef $ephemeralUser Recipient for ephemeral messages.
     * @param ?string $status Typing or status hint, null for none.
     */
    public function __construct(
        public ?string $text = null,
        public ?Card $card = null,
        public array $attachments = [],
        public ?UserRef $ephemeralUser = null,
        public ?string $status = null,
    ) {
    }

    /**
     * Text-only message.
     *
     * @param string $text Message text.
     * @return static
     */
    public static function text(string $text): static
    {
        return new self($text);
    }

    /**
     * Card message.
     *
     * @param \Crustum\AiInteraction\Card\Card $card Message card.
     * @return static
     */
    public static function card(Card $card): static
    {
        return new self(card: $card);
    }
}
