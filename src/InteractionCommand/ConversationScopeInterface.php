<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\InteractionCommand;

use Crustum\Ai\Contracts\ConversationStore;
use Crustum\Ai\Contracts\VerifiesConversationOwnership;

/**
 * Conversation scope owned by the adapter participant.
 *
 * Selection, switching, creation, listing and ownership checks for the
 * conversations the participant may see.
 */
interface ConversationScopeInterface
{
    /**
     * Returns the selected conversation identifier.
     *
     * @return string|null Selected conversation identifier or null when none is selected.
     */
    public function conversationId(): ?string;

    /**
     * Selects a conversation owned by the adapter participant.
     *
     * The answering agent continues the selected conversation when it remembers.
     *
     * @param string $conversationId Conversation identifier.
     * @return void
     * @throws \InvalidArgumentException When the conversation does not belong to the adapter participant.
     */
    public function useConversation(string $conversationId): void;

    /**
     * Starts a fresh conversation for the adapter participant and selects it.
     *
     * The replaced conversation row is kept where it is stored. The answering
     * agent continues the new conversation when it remembers.
     *
     * @param string|null $title Conversation title.
     * @return string New conversation identifier.
     */
    public function startConversation(?string $title = null): string;

    /**
     * Returns the driver conversation store.
     *
     * @return \Crustum\Ai\Contracts\ConversationStore&\Crustum\Ai\Contracts\VerifiesConversationOwnership Driver conversation store.
     */
    public function conversationStore(): ConversationStore&VerifiesConversationOwnership;

    /**
     * Returns the adapter participant type.
     *
     * @return string|null Participant type or null for anonymous interactions.
     */
    public function participantType(): ?string;

    /**
     * Returns the adapter participant identifier.
     *
     * @return string|int|null Participant identifier or null for anonymous interactions.
     */
    public function participantId(): string|int|null;

    /**
     * Returns the adapter participant.
     *
     * @return object|null Participant object or null for anonymous interactions.
     */
    public function participant(): ?object;

    /**
     * Lists participant conversations, newest first.
     *
     * @return list<\Crustum\Ai\Model\Entity\Conversation> Participant conversations, newest first.
     */
    public function conversationSummaries(): array;
}
