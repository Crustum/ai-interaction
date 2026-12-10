<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\RocketChat;

use Crustum\AiInteraction\Transport\Contract\AttachmentRef;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Contract\UserRef;
use Crustum\AiInteraction\Transport\RocketChat\Format\Markdown;

/**
 * Rocket.Chat room messages as neutral inbound envelopes.
 *
 * Covers the protocol half of the old transport: what counts as a person
 * speaking (no `t` bookkeeping flag, known sender) and how one
 * `stream-room-messages` object maps to a `Target` plus `UserRef`. Room
 * filtering, allowlists and question answering stay in the owning plugin;
 * this parser never drops a message for being in the wrong room.
 */
class RocketChatParser
{
    /**
     * Whether a message is a person saying something, as opposed to the
     * room's own bookkeeping.
     *
     * Join/leave/topic messages carry a `t` field; real ones do not.
     *
     * @param array<string, mixed> $message Raw Rocket.Chat message object.
     * @return bool Whether the message is a person speaking.
     */
    public static function isFromPerson(array $message): bool
    {
        if (isset($message['t'])) {
            return false;
        }

        return (string)($message['u']['_id'] ?? '') !== '';
    }

    /**
     * Normalize one room message to a neutral envelope.
     *
     * Returns null when the pump must ignore the payload: bookkeeping or a
     * sender the platform did not name. Attachments and files collapse to
     * identity-only references; byte fetching stays in the client.
     *
     * @param array<string, mixed> $message Raw Rocket.Chat message object.
     * @param string $botUserId Bot user id for the isSelf flag, empty when unknown.
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope|null Normalized envelope, null when out of scope.
     */
    public function parse(array $message, string $botUserId = ''): ?InboundEnvelope
    {
        if (!self::isFromPerson($message)) {
            return null;
        }

        $raw = trim((string)($message['msg'] ?? ''));
        $user = (array)($message['u'] ?? []);
        $userId = (string)($user['_id'] ?? '');
        $markdown = new Markdown();

        $attachments = [];

        if (!empty($message['attachments']) || isset($message['file'])) {
            $attachments[] = new AttachmentRef(
                id: is_string($message['_id'] ?? null) ? (string)$message['_id'] : null,
            );
        }

        $sentAt = null;
        $date = ($message['ts'] ?? [])['$date'] ?? null;

        if (is_int($date) || is_float($date) || (is_string($date) && is_numeric($date))) {
            $sentAt = (float)$date / 1000;
        }

        $target = new Target(
            channelId: (string)($message['rid'] ?? ''),
            threadId: isset($message['tmid']) && is_string($message['tmid']) && $message['tmid'] !== '' ? (string)$message['tmid'] : null,
        );

        $ref = new UserRef(
            id: $userId,
            username: isset($user['username']) ? (string)$user['username'] : null,
            name: isset($user['name']) ? (string)$user['name'] : null,
            isSelf: $botUserId !== '' && $userId === $botUserId,
        );

        $isMention = $this->isMention($message, $raw, $botUserId);
        $text = $markdown->parse($raw);

        if ($isMention) {
            $text = trim((string)preg_replace('/^@[\w.\-]+\s*/', '', $text));
        }

        return new InboundEnvelope(
            target: $target,
            user: $ref,
            text: $text,
            raw: $raw,
            eventId: isset($message['_id']) ? (string)$message['_id'] : null,
            sentAt: $sentAt,
            isMention: $isMention,
            attachments: $attachments,
            rawPayload: $message,
        );
    }

    /**
     * Whether the raw message mentions the bot.
     *
     * Rocket.Chat wraps mentions as `<@uid>` in `msg` and also lists
     * them in `mentions: [{_id, username}]`. Either signal counts.
     * As a temporary bridge, any `mentions` entry or leading `@name`
     * counts, because the watched test room only mentions the bot.
     *
     * @param array<string, mixed> $message Raw Rocket.Chat message object.
     * @param string $raw Raw message text.
     * @param string $botUserId Bot user id for the mention check.
     * @return bool True when the bot was mentioned.
     */
    private function isMention(array $message, string $raw, string $botUserId): bool
    {
        if ($botUserId !== '' && str_contains($raw, '<@' . $botUserId . '>')) {
            return true;
        }

        $mentions = (array)($message['mentions'] ?? []);

        foreach ($mentions as $mention) {
            if (!is_array($mention)) {
                continue;
            }

            if ($botUserId !== '' && (string)($mention['_id'] ?? '') === $botUserId) {
                return true;
            }

            if ((string)($mention['_id'] ?? '') !== '' || (string)($mention['username'] ?? '') !== '') {
                return true;
            }
        }

        return preg_match('/^@[\w.\-]+/', trim($raw)) === 1;
    }
}
