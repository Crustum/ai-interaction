<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Teams;

use Cake\Chronos\Chronos;
use Cake\Utility\Hash;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Teams\Format\AdaptiveCard;

/**
 * Teams webhook parser.
 *
 * Turns Bot Framework activities into neutral envelopes with
 * `Target{channelId: conversation, threadId: reply chain}`:
 *
 * - personal chats arrive as direct messages, channel reply chains arrive
 *   with the root activity as thread;
 * - the bot mention is stripped, other mentions stay as `@name`;
 * - Adaptive Card submits arrive as action data.
 */
class TeamsWebhookParser
{
    /**
     * Create a new webhook parser.
     *
     * @param \Crustum\AiInteraction\Transport\Teams\TeamsClient $client Teams client
     */
    public function __construct(
        protected readonly TeamsClient $client,
    ) {
    }

    /**
     * Whether the bearer token verifies for the activity.
     *
     * @param string $token Bearer JWT
     * @param array<string, mixed> $payload Bot Framework activity
     * @return bool
     */
    public function verify(string $token, array $payload): bool
    {
        return $this->client->verify($token, $payload);
    }

    /**
     * Envelopes for the payload.
     *
     * @param array<string, mixed> $payload Bot Framework activity
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    public function parse(array $payload): array
    {
        if (($payload['type'] ?? null) !== 'message' || !isset($payload['conversation']['id'])) {
            return [];
        }

        $target = $this->client->target($payload);
        $this->client->rememberServiceUrl($target, (string)($payload['serviceUrl'] ?? ''));

        $value = $payload['value'] ?? null;

        if (is_array($value) && isset($value[AdaptiveCard::ACTION_KEY])) {
            return [$this->action($payload, $target, $value)];
        }

        $text = $this->text($payload);

        if ($text === '') {
            return [];
        }

        return [new InboundEnvelope(
            target: $target,
            user: $this->client->userRef($payload),
            text: $text,
            raw: $text,
            eventId: isset($payload['id']) ? (string)$payload['id'] : null,
            sentAt: $this->timestamp((string)($payload['timestamp'] ?? '')),
            isMention: $this->isMention($payload),
            isDirectMessage: $target->directMessage,
            rawPayload: $payload,
        )];
    }

    /**
     * Action envelope for the Adaptive Card submit.
     *
     * @param array<string, mixed> $payload Bot Framework activity
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param array<string, mixed> $value Submit value
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope
     */
    protected function action(array $payload, Target $target, array $value): InboundEnvelope
    {
        $select = $value[AdaptiveCard::SELECT_KEY] ?? null;
        $selected = is_string($select) ? $value[$select] ?? null : $value[AdaptiveCard::VALUE_KEY] ?? null;

        return new InboundEnvelope(
            target: $target,
            user: $this->client->userRef($payload),
            text: '',
            raw: '',
            eventId: isset($payload['id']) ? (string)$payload['id'] : null,
            sentAt: $this->timestamp((string)($payload['timestamp'] ?? '')),
            isMention: false,
            isDirectMessage: $target->directMessage,
            rawPayload: $payload,
            action: [
                'actionId' => (string)$value[AdaptiveCard::ACTION_KEY],
                'value' => is_scalar($selected) ? (string)$selected : null,
                'messageId' => isset($payload['replyToId']) ? (string)$payload['replyToId'] : null,
            ],
        );
    }

    /**
     * Plain text for the activity.
     *
     * @param array<string, mixed> $payload Bot Framework activity
     * @return string
     */
    protected function text(array $payload): string
    {
        $text = (string)($payload['text'] ?? '');

        foreach ($this->botMentions($payload) as $mention) {
            $text = str_replace((string)($mention['text'] ?? ''), '', $text);
        }

        return trim(html_entity_decode((string)preg_replace('/<at>(.*?)<\/at>/s', '@$1', $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Whether the activity mentions the bot.
     *
     * @param array<string, mixed> $payload Bot Framework activity
     * @return bool
     */
    public function isMention(array $payload): bool
    {
        return $this->botMentions($payload) !== [];
    }

    /**
     * Bot mentions in the activity.
     *
     * @param array<string, mixed> $payload Bot Framework activity
     * @return array<int, array<string, mixed>>
     */
    protected function botMentions(array $payload): array
    {
        $bot = Hash::get($payload, 'recipient.id');

        return array_values(array_filter(
            is_array($payload['entities'] ?? null) ? $payload['entities'] : [],
            fn(mixed $entity): bool => is_array($entity)
                && ($entity['type'] ?? null) === 'mention'
                && $bot !== null
                && Hash::get($entity, 'mentioned.id') === $bot,
        ));
    }

    /**
     * Message timestamp as a Unix timestamp.
     *
     * @param string $timestamp Activity timestamp
     * @return float|null
     */
    protected function timestamp(string $timestamp): ?float
    {
        if ($timestamp === '') {
            return null;
        }

        $parsed = Chronos::parse($timestamp, 'UTC');

        return (float)$parsed->getTimestamp() + (int)$parsed->format('u') / 1_000_000;
    }
}
