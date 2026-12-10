<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Telegram;

use Crustum\AiInteraction\Transport\Contract\AttachmentRef;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Contract\UserRef;

/**
 * Telegram webhook update parser.
 *
 * Ported from AiDialog TelegramDriver inbound handling (`events`,
 * `messageEvents`, `callbackEvent`, `reactionEvents`): a webhook update
 * becomes a list of neutral {@see \Crustum\AiInteraction\Transport\Contract\InboundEnvelope}
 * with `eventId = update_id`. The long-poll transport reuses the same shape,
 * so webhook and poll arrivals are identical by construction.
 *
 * Commands stay visible as full text (`/status production`); the adapter
 * re-detects them with {@see isCommand()} and splits them with
 * {@see parseCommand()}. Account keys, deep links and mentions stay in
 * AiDialog (KeysAccounts/ProvidesDeepLinks are never Transport code).
 */
class TelegramWebhookParser
{
    /**
     * Media mime types.
     *
     * @var array<string, string>
     */
    protected const array MEDIA = [
        'photo' => 'image/jpeg',
        'sticker' => 'image/webp',
        'document' => 'application/octet-stream',
        'audio' => 'application/octet-stream',
        'voice' => 'audio/ogg',
        'video' => 'application/octet-stream',
        'video_note' => 'video/mp4',
        'animation' => 'application/octet-stream',
    ];

    /**
     * Create a new webhook parser.
     *
     * @param string $botUsername Bot username without a leading @, for mentions and self detection.
     * @param \Crustum\AiInteraction\Transport\Telegram\TelegramClient|null $client Bot API client answering callback queries.
     */
    public function __construct(
        protected string $botUsername = '',
        protected ?TelegramClient $client = null,
    ) {
    }

    /**
     * Whether the webhook secret matches, with a timing-safe comparison.
     *
     * @param string $configuredSecret Configured webhook secret, empty when unset.
     * @param string $providedToken Token from the X-Telegram-Bot-Api-Secret-Token header.
     * @return bool
     */
    public function verify(string $configuredSecret, string $providedToken): bool
    {
        return $configuredSecret !== '' && hash_equals($configuredSecret, $providedToken);
    }

    /**
     * Inbound envelopes for the update.
     *
     * @param array<string, mixed> $update Webhook update payload.
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    public function events(array $update): array
    {
        $eventId = isset($update['update_id']) ? (string)$update['update_id'] : null;
        $message = $update['message'] ?? $update['edited_message'] ?? $update['channel_post'] ?? $update['edited_channel_post'] ?? null;

        $envelopes = [];

        if (is_array($message)) {
            $envelopes[] = $this->messageEnvelope($message, $eventId);
        }

        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            $envelopes[] = $this->callbackEnvelope($update['callback_query'], $eventId);
        }

        if (isset($update['message_reaction']) && is_array($update['message_reaction'])) {
            array_push($envelopes, ...$this->reactionEnvelopes($update['message_reaction'], $eventId));
        }

        return $envelopes;
    }

    /**
     * Whether the message is a bot command.
     *
     * A leading `bot_command` entity at offset 0 marks a command; a command
     * addressed to another bot (`/status@other_bot`) is plain text.
     *
     * @param array<string, mixed> $message Telegram message.
     * @return bool
     */
    public function isCommand(array $message): bool
    {
        $entities = isset($message['text']) ? $message['entities'] ?? [] : $message['caption_entities'] ?? [];

        $hasLeadingCommand = collection(is_array($entities) ? $entities : [])
            ->filter(fn(mixed $entity): bool => is_array($entity)
                && ($entity['type'] ?? null) === 'bot_command'
                && ($entity['offset'] ?? null) === 0)
            ->count() > 0;

        if (!$hasLeadingCommand) {
            return false;
        }

        [$command] = $this->splitCommand((string)($message['text'] ?? $message['caption'] ?? ''));

        $position = strpos($command, '@');
        $target = $position === false ? '' : substr($command, $position + 1);

        if (!str_contains($command, '@') || $target === '') {
            return true;
        }

        $username = strtolower($this->botUsername());

        return $username !== '' && strtolower($target) === $username;
    }

    /**
     * Split the command name from its arguments.
     *
     * @param string $text Command text.
     * @return array{0: string, 1: string}
     */
    public static function parseCommand(string $text): array
    {
        [$command, $arguments] = self::splitCommandText($text);
        $position = strpos($command, '@');
        $name = $position === false ? $command : substr($command, 0, $position);

        return [ltrim($name, '/'), trim($arguments)];
    }

    /**
     * Message envelope.
     *
     * @param array<string, mixed> $message Telegram message.
     * @param string|null $eventId Update id.
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope
     */
    protected function messageEnvelope(array $message, ?string $eventId): InboundEnvelope
    {
        /** @var array<string, mixed> $chat */
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];

        $channelId = (string)($chat['id'] ?? '');
        $threadId = isset($message['message_thread_id']) ? (string)$message['message_thread_id'] : null;
        $isDirectMessage = $this->isPrivateChat($message['chat'] ?? null);
        $text = (string)($message['text'] ?? $message['caption'] ?? '');

        return new InboundEnvelope(
            new Target($channelId, $threadId, $isDirectMessage),
            $this->user($this->sender($message)),
            $text,
            $text,
            $eventId,
            (float)(int)($message['date'] ?? 0),
            isset($message['edit_date']) ? (float)(int)$message['edit_date'] : null,
            $this->isMention($text),
            $isDirectMessage,
            $this->attachments($message),
            $message,
        );
    }

    /**
     * Message attachments.
     *
     * @param array<string, mixed> $message Telegram message.
     * @return list<\Crustum\AiInteraction\Transport\Contract\AttachmentRef>
     */
    protected function attachments(array $message): array
    {
        $attachments = [];

        foreach (static::MEDIA as $key => $fallback) {
            $attachment = $this->mediaAttachment($message, $key, $fallback);

            if ($attachment instanceof AttachmentRef) {
                $attachments[] = $attachment;
            }
        }

        return $attachments;
    }

    /**
     * Media attachment.
     *
     * @param array<string, mixed> $message Telegram message.
     * @param string $key Media key.
     * @param string $fallback Fallback mime type.
     * @return \Crustum\AiInteraction\Transport\Contract\AttachmentRef|null
     */
    protected function mediaAttachment(array $message, string $key, string $fallback): ?AttachmentRef
    {
        $media = $message[$key] ?? null;

        if ($key === 'photo' && is_array($media)) {
            $last = end($media);

            $media = is_array($last) ? $last : null;
        }

        if (!is_array($media) || ($media['file_id'] ?? '') === '') {
            return null;
        }

        $mimeType = (string)($media['mime_type'] ?? $fallback);

        return new AttachmentRef(
            (string)$media['file_id'],
            null,
            $mimeType,
            is_string($media['file_name'] ?? null) ? $media['file_name'] : null,
            isset($media['file_size']) ? (int)$media['file_size'] : null,
        );
    }

    /**
     * Callback envelope.
     *
     * @param array<string, mixed> $query Callback query.
     * @param string|null $eventId Update id.
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope
     */
    protected function callbackEnvelope(array $query, ?string $eventId): InboundEnvelope
    {
        $this->client?->answerCallback((string)($query['id'] ?? ''));

        $data = (string)($query['data'] ?? '');
        $position = strpos($data, '|');
        $actionId = $position === false ? $data : substr($data, 0, $position);

        /** @var array<string, mixed> $message */
        $message = is_array($query['message'] ?? null) ? $query['message'] : [];
        /** @var array<string, mixed> $from */
        $from = is_array($query['from'] ?? null) ? $query['from'] : [];

        /** @var array<string, mixed> $chat */
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $channelId = (string)($chat['id'] ?? '');
        $isDirectMessage = $this->isPrivateChat($message['chat'] ?? null);

        return new InboundEnvelope(
            new Target($channelId, null, $isDirectMessage),
            $this->user($from),
            $data,
            $data,
            $eventId,
            isset($message['date']) ? (float)(int)$message['date'] : null,
            null,
            false,
            $isDirectMessage,
            [],
            $query,
            [
                'actionId' => $actionId === '' ? 'telegram_callback' : $actionId,
                'value' => $position === false ? null : substr($data, $position + 1),
                'messageId' => isset($message['message_id']) ? (string)$message['message_id'] : null,
            ],
        );
    }

    /**
     * Reaction envelopes.
     *
     * @param array<string, mixed> $update Message reaction update.
     * @param string|null $eventId Update id.
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    protected function reactionEnvelopes(array $update, ?string $eventId): array
    {
        $old = $this->reactionEmojis($update['old_reaction'] ?? []);
        $new = $this->reactionEmojis($update['new_reaction'] ?? []);

        /** @var list<string> $added */
        $added = collection($new)->filter(fn(string $emoji): bool => !in_array($emoji, $old, true))->toList();
        /** @var list<string> $removed */
        $removed = collection($old)->filter(fn(string $emoji): bool => !in_array($emoji, $new, true))->toList();

        /** @var list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope> $envelopes */
        $envelopes = [
            ...collection($added)->map(fn(string $emoji): InboundEnvelope => $this->reactionEnvelope($update, $emoji, true, $eventId === null ? null : $eventId . ':added:' . $emoji))->toList(),
            ...collection($removed)->map(fn(string $emoji): InboundEnvelope => $this->reactionEnvelope($update, $emoji, false, $eventId === null ? null : $eventId . ':removed:' . $emoji))->toList(),
        ];

        return $envelopes;
    }

    /**
     * Reaction emojis.
     *
     * @param mixed $reactions Update reactions.
     * @return list<string>
     */
    protected function reactionEmojis(mixed $reactions): array
    {
        /** @var list<string> $emojis */
        $emojis = collection(is_array($reactions) ? $reactions : [])
            ->map(fn(mixed $reaction): string => is_array($reaction) ? match ($reaction['type'] ?? null) {
                'emoji' => is_string($reaction['emoji'] ?? null) ? $reaction['emoji'] : '',
                'custom_emoji' => 'custom_emoji:' . (is_string($reaction['custom_emoji_id'] ?? null) ? $reaction['custom_emoji_id'] : ''),
                default => '',
            } : '')
            ->filter(fn(string $emoji): bool => $emoji !== '')
            ->toList();

        return $emojis;
    }

    /**
     * Reaction envelope.
     *
     * @param array<string, mixed> $update Message reaction update.
     * @param string $emoji Reaction emoji.
     * @param bool $added Whether the reaction was added.
     * @param string|null $eventId Update id.
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope
     */
    protected function reactionEnvelope(array $update, string $emoji, bool $added, ?string $eventId): InboundEnvelope
    {
        /** @var array<string, mixed> $user */
        $user = is_array($update['user'] ?? null) ? $update['user'] : (is_array($update['actor_chat'] ?? null) ? $update['actor_chat'] : []);

        /** @var array<string, mixed> $chat */
        $chat = is_array($update['chat'] ?? null) ? $update['chat'] : [];
        $channelId = (string)($chat['id'] ?? '');
        $isDirectMessage = $this->isPrivateChat($update['chat'] ?? null);

        return new InboundEnvelope(
            new Target($channelId, null, $isDirectMessage),
            $this->user($user),
            '',
            '',
            $eventId,
            null,
            null,
            false,
            $isDirectMessage,
            [],
            $update,
            null,
            [
                'emoji' => $emoji,
                'added' => $added,
                'messageId' => isset($update['message_id']) ? (string)$update['message_id'] : null,
            ],
        );
    }

    /**
     * Sender user.
     *
     * @param array<string, mixed> $message Telegram message.
     * @return array<string, mixed>
     */
    protected function sender(array $message): array
    {
        /** @var array<string, mixed> $chat */
        $chat = is_array($message['sender_chat'] ?? null) ? $message['sender_chat'] : (is_array($message['chat'] ?? null) ? $message['chat'] : []);
        /** @var array<string, mixed> $from */
        $from = is_array($message['from'] ?? null) ? $message['from'] : $chat;

        return ($message['is_automatic_forward'] ?? false) === true ? $chat : $from;
    }

    /**
     * Thread user.
     *
     * @param array<string, mixed> $data Sender data.
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef
     */
    protected function user(array $data): UserRef
    {
        $name = trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''));

        return new UserRef(
            (string)($data['id'] ?? ''),
            isset($data['username']) ? (string)$data['username'] : null,
            $name !== '' ? $name : (isset($data['title']) ? (string)$data['title'] : null),
            (bool)($data['is_bot'] ?? false),
            $this->isSelf($data),
        );
    }

    /**
     * Whether the sender is the bot.
     *
     * @param array<string, mixed> $user Sender data.
     * @return bool
     */
    protected function isSelf(array $user): bool
    {
        $username = strtolower($this->botUsername());

        return $username !== ''
            && (bool)($user['is_bot'] ?? false)
            && strtolower(ltrim((string)($user['username'] ?? ''), '@')) === $username;
    }

    /**
     * Bot username.
     *
     * @return string
     */
    protected function botUsername(): string
    {
        return ltrim($this->botUsername, '@');
    }

    /**
     * Whether the text mentions the bot.
     *
     * @param string $text Message text.
     * @return bool
     */
    protected function isMention(string $text): bool
    {
        $username = $this->botUsername();

        return $username !== '' && preg_match('/@' . preg_quote($username, '/') . '(?![a-z0-9_-])/iu', $text) === 1;
    }

    /**
     * Whether the chat is private.
     *
     * @param mixed $chat Telegram chat.
     * @return bool
     */
    protected function isPrivateChat(mixed $chat): bool
    {
        return is_array($chat) && ($chat['type'] ?? null) === 'private';
    }

    /**
     * Split the command name from its arguments.
     *
     * @param string $text Command text.
     * @return array{0: string, 1: string}
     */
    protected function splitCommand(string $text): array
    {
        return self::splitCommandText($text);
    }

    /**
     * Split the command name from its arguments.
     *
     * @param string $text Command text.
     * @return array{0: string, 1: string}
     */
    protected static function splitCommandText(string $text): array
    {
        $length = strcspn($text, " \t\n\r\0\x0B");

        return [substr($text, 0, $length), substr($text, $length)];
    }
}
