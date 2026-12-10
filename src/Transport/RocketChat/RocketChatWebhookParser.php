<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\RocketChat;

use Crustum\AiInteraction\Transport\Contract\AttachmentRef;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Contract\UserRef;
use Crustum\AiInteraction\Transport\RocketChat\Format\Markdown;

/**
 * Rocket.Chat outgoing-integration payloads as neutral inbound envelopes.
 *
 * The outgoing webhook shape is flat (`channel_id`, `message_id`, `user_id`,
 * `text`) and differs from the DDP `stream-room-messages` envelope that
 * `RocketChatParser` handles. Both produce the same `InboundEnvelope` shape
 * with `Target{channelId, threadId: null}`.
 */
class RocketChatWebhookParser
{
    /**
     * Whether the payload carries the configured integration token.
     *
     * @param array<string, mixed> $payload Outgoing webhook payload.
     * @param string $token Configured integration token.
     * @return bool
     */
    public function verify(array $payload, string $token): bool
    {
        $presented = (string)($payload['token'] ?? '');

        return $token !== '' && $presented !== '' && hash_equals($token, $presented);
    }

    /**
     * Normalize one outgoing-integration payload to a neutral envelope.
     *
     * Returns null when the payload is not a person speaking: bookkeeping
     * pings without a sender, or edited-message echoes the pump must ignore
     * (edits arrive without the `t` bookkeeping flag, so only the sender
     * check applies here).
     *
     * @param array<string, mixed> $payload Outgoing webhook payload.
     * @param string $botUserId Bot user id for the isSelf flag, empty when unknown.
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope|null Normalized envelope, null when out of scope.
     */
    public function parse(array $payload, string $botUserId = ''): ?InboundEnvelope
    {
        $userId = (string)($payload['user_id'] ?? '');

        if ($userId === '') {
            return null;
        }

        $raw = trim((string)($payload['text'] ?? ''));
        $markdown = new Markdown();

        $target = new Target(
            channelId: (string)($payload['channel_id'] ?? ''),
        );

        if ($target->channelId === '') {
            return null;
        }

        $ref = new UserRef(
            id: $userId,
            username: isset($payload['user_name']) ? (string)$payload['user_name'] : null,
            isSelf: $botUserId !== '' && $userId === $botUserId,
        );

        return new InboundEnvelope(
            target: $target,
            user: $ref,
            text: $markdown->parse($raw),
            raw: $raw,
            eventId: isset($payload['message_id']) ? (string)$payload['message_id'] : null,
            sentAt: $this->sentAt($payload),
            attachments: $this->attachments($payload),
            rawPayload: $payload,
        );
    }

    /**
     * Sent timestamp from the payload, if parseable.
     *
     * @param array<string, mixed> $payload Outgoing webhook payload.
     * @return ?float
     */
    private function sentAt(array $payload): ?float
    {
        $timestamp = $payload['timestamp'] ?? null;

        if (is_int($timestamp) || is_float($timestamp)) {
            return (float)$timestamp / 1000;
        }

        if (is_string($timestamp) && $timestamp !== '') {
            $parsed = strtotime($timestamp);

            if ($parsed !== false) {
                return (float)$parsed;
            }
        }

        return null;
    }

    /**
     * Inbound attachments as identity-only references.
     *
     * @param array<string, mixed> $payload Outgoing webhook payload.
     * @return list<\Crustum\AiInteraction\Transport\Contract\AttachmentRef>
     */
    private function attachments(array $payload): array
    {
        if (empty($payload['attachments']) && !isset($payload['file'])) {
            return [];
        }

        return [new AttachmentRef(
            id: is_string($payload['message_id'] ?? null) ? (string)$payload['message_id'] : null,
        )];
    }
}
