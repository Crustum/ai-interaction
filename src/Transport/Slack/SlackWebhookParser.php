<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Slack;

use Cake\Utility\Hash;
use Crustum\AiInteraction\Transport\Contract\AttachmentRef;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Contract\UserRef;
use Crustum\AiInteraction\Transport\Slack\Format\BlockKit;
use Crustum\AiInteraction\Transport\Slack\Format\Markdown;

/**
 * Slack webhook payload parser.
 *
 * Turns Events API callbacks, interactivity payloads, and slash commands
 * into neutral inbound envelopes. No threads, no agent loop, no HTTP: the
 * bot identity travels with the parser, and whatever the payload already
 * carries (authorizations, app mentions) wins over it.
 */
class SlackWebhookParser
{
    /**
     * Ignored subtypes.
     *
     * @var array<int, string>
     */
    protected const array IGNORED_SUBTYPES = [
        'message_replied',
        'tombstone',
        'ekm_access_denied',
        'channel_join',
        'channel_leave',
        'channel_topic',
        'channel_purpose',
        'channel_name',
        'channel_archive',
        'channel_unarchive',
        'group_join',
        'group_leave',
        'group_topic',
        'group_purpose',
        'group_name',
        'group_archive',
        'group_unarchive',
    ];

    /**
     * Ignored file modes.
     *
     * @var array<int, string>
     */
    protected const array IGNORED_FILE_MODES = ['tombstone', 'hidden_by_limit'];

    /**
     * @param string $botUserId Bot user id for mention and self detection.
     * @param string $botId Bot id for self detection.
     * @param string $appId App id for self detection.
     */
    public function __construct(
        protected string $botUserId = '',
        protected string $botId = '',
        protected string $appId = '',
    ) {
    }

    /**
     * Whether the request signature is valid.
     *
     * @param string $body Raw request body.
     * @param string $timestamp X-Slack-Request-Timestamp header value.
     * @param string $signature X-Slack-Signature header value.
     * @param string $secret Webhook secret.
     * @return bool
     */
    public function verify(string $body, string $timestamp, string $signature, string $secret): bool
    {
        if ($secret === '' || $timestamp === '' || abs(time() - (int)$timestamp) > 300) {
            return false;
        }

        $expected = 'v0=' . hash_hmac('sha256', "v0:{$timestamp}:{$body}", $secret);

        return hash_equals($expected, $signature);
    }

    /**
     * Inline response for the url_verification challenge.
     *
     * @param array<string, mixed> $data Webhook payload.
     * @return string|null Challenge JSON, null for anything else.
     */
    public function createInlineResponse(array $data): ?string
    {
        if (($data['type'] ?? null) !== 'url_verification') {
            return null;
        }

        return (string)json_encode(['challenge' => $data['challenge'] ?? null]);
    }

    /**
     * Inbound envelopes for the payload.
     *
     * @param array<string, mixed> $payload Webhook payload.
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope> Inbound envelopes.
     */
    public function parse(array $payload): array
    {
        if (isset($payload['payload']) && is_string($payload['payload'])) {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($payload['payload'], true) ?? [];
        }

        if (isset($payload['command'])) {
            return [$this->commandEvent($payload)];
        }

        if (($payload['type'] ?? null) === 'block_actions') {
            return $this->actionEvents($payload);
        }

        if (($payload['type'] ?? null) === 'event_callback') {
            return $this->callbackEvents($payload);
        }

        return [];
    }

    /**
     * Callback events.
     *
     * @param array<string, mixed> $payload Webhook payload.
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    protected function callbackEvents(array $payload): array
    {
        /** @var array<string, mixed> $event */
        $event = (array)($payload['event'] ?? []);
        $botUserId = (string)Hash::get($payload, 'authorizations.0.user_id', '') ?: $this->botUserId;
        $eventId = isset($payload['event_id']) ? (string)$payload['event_id'] : null;
        $appId = (string)($payload['api_app_id'] ?? '');

        if ($botUserId !== '') {
            $this->botUserId = $botUserId;
        }

        if ($appId !== '') {
            $this->appId = $appId;
        }

        return match ($event['type'] ?? null) {
            'app_mention' => [$this->messageEvent($event, $botUserId, $eventId, true)],
            'message' => $this->plainMessageEvents($event, $botUserId, $eventId),
            'reaction_added' => [$this->reactionEvent($event, $botUserId)],
            'reaction_removed' => [$this->reactionEvent($event, $botUserId, false)],
            default => [],
        };
    }

    /**
     * Plain message events.
     *
     * @param array<string, mixed> $event Slack event.
     * @param string $botUserId Bot user id.
     * @param string|null $eventId Slack event id.
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    protected function plainMessageEvents(array $event, string $botUserId, ?string $eventId): array
    {
        if (($event['subtype'] ?? null) === 'message_changed') {
            /** @var array<string, mixed> $message */
            $message = (array)($event['message'] ?? []);

            if (($event['channel'] ?? '') === '' || ($message['ts'] ?? '') === '') {
                return [];
            }

            return [($message['subtype'] ?? null) === 'tombstone'
                ? $this->messageDeletedEvent($event, $botUserId, $eventId)
                : $this->messageUpdatedEvent($event, $botUserId, $eventId)];
        }

        if (($event['subtype'] ?? null) === 'message_deleted') {
            /** @var array<string, mixed> $previous */
            $previous = (array)($event['previous_message'] ?? []);

            if (($event['channel'] ?? '') === '' || (($event['deleted_ts'] ?? $previous['ts'] ?? '') === '')) {
                return [];
            }

            return [$this->messageDeletedEvent($event, $botUserId, $eventId)];
        }

        if (($event['hidden'] ?? false) === true || in_array($event['subtype'] ?? null, self::IGNORED_SUBTYPES, true)) {
            return [];
        }

        return [$this->messageEvent(
            $event,
            $botUserId,
            $eventId,
            $botUserId !== '' && str_contains((string)($event['text'] ?? ''), "<@{$botUserId}>"),
        )];
    }

    /**
     * Message updated event.
     *
     * Edits keep the message timestamp as their identity and carry the
     * edit time separately.
     *
     * @param array<string, mixed> $event Slack event.
     * @param string $botUserId Bot user id.
     * @param string|null $eventId Slack event id.
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope
     */
    protected function messageUpdatedEvent(array $event, string $botUserId, ?string $eventId): InboundEnvelope
    {
        /** @var array<string, mixed> $message */
        $message = (array)($event['message'] ?? []);
        $channel = (string)($event['channel'] ?? '');
        $threadTs = $message['thread_ts'] ?? $message['ts'] ?? null;
        $target = new Target($channel, is_string($threadTs) ? $threadTs : null, $this->isDirectMessage($event));
        $envelope = $this->normalizeMessage(
            $message,
            $target,
            $eventId,
            false,
            isset($message['user']) ? $botUserId : '',
        );

        return new InboundEnvelope(
            $envelope->target,
            $envelope->user,
            $envelope->text,
            $envelope->raw,
            $envelope->eventId,
            $envelope->sentAt,
            $envelope->editedAt,
            $envelope->isMention,
            $envelope->isDirectMessage,
            $envelope->attachments,
            $event,
        );
    }

    /**
     * Message deleted event.
     *
     * Deletions carry no text: the raw payload keeps the subtype that
     * explains why the message is gone.
     *
     * @param array<string, mixed> $event Slack event.
     * @param string $botUserId Bot user id.
     * @param string|null $eventId Slack event id.
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope
     */
    protected function messageDeletedEvent(array $event, string $botUserId, ?string $eventId): InboundEnvelope
    {
        /** @var array<string, mixed> $previous */
        $previous = (array)($event['previous_message'] ?? []);
        /** @var array<string, mixed> $message */
        $message = (array)($event['message'] ?? []);
        $messageId = (string)($event['deleted_ts'] ?? $previous['ts'] ?? $message['ts'] ?? '');
        $channel = (string)($event['channel'] ?? '');
        $threadTs = $previous['thread_ts'] ?? $previous['ts'] ?? $message['thread_ts'] ?? $message['ts'] ?? ($messageId !== '' ? $messageId : null);
        $target = new Target($channel, is_string($threadTs) ? $threadTs : null, $this->isDirectMessage($event));
        $userId = (string)($previous['user'] ?? '');
        $deletedAt = (string)($event['event_ts'] ?? $event['ts'] ?? '');

        return new InboundEnvelope(
            $target,
            new UserRef($userId, isSelf: $userId !== '' && $userId === $botUserId),
            '',
            '',
            eventId: $eventId,
            sentAt: $deletedAt !== '' ? (float)$deletedAt : null,
            isDirectMessage: $this->isDirectMessage($event),
            rawPayload: $event,
        );
    }

    /**
     * Message event.
     *
     * @param array<string, mixed> $event Slack event.
     * @param string $botUserId Bot user id.
     * @param string|null $eventId Slack event id.
     * @param bool $isMention Whether the bot is mentioned.
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope
     */
    protected function messageEvent(array $event, string $botUserId, ?string $eventId, bool $isMention): InboundEnvelope
    {
        $channel = (string)($event['channel'] ?? '');
        $ts = (string)($event['ts'] ?? '');
        $threadTs = $event['thread_ts'] ?? ($ts !== '' ? $ts : null);
        $target = new Target($channel, is_string($threadTs) ? $threadTs : null, $this->isDirectMessage($event));

        return $this->normalizeMessage(
            $event,
            $target,
            $eventId,
            $isMention,
            isset($event['user']) ? $botUserId : '',
        );
    }

    /**
     * Whether the event is a direct message.
     *
     * @param array<string, mixed> $event Slack event.
     * @return bool
     */
    protected function isDirectMessage(array $event): bool
    {
        return ($event['channel_type'] ?? null) === 'im';
    }

    /**
     * Normalized message envelope.
     *
     * Text arrives as platform markup and leaves parsed for the agent.
     *
     * @param array<string, mixed> $message Slack message.
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target.
     * @param string|null $eventId Slack event id.
     * @param bool $isMention Whether the bot is mentioned.
     * @param string $authorizedUserId Authorized user id.
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope
     */
    protected function normalizeMessage(array $message, Target $target, ?string $eventId = null, bool $isMention = false, string $authorizedUserId = ''): InboundEnvelope
    {
        $ts = (string)($message['ts'] ?? '');
        $userId = (string)($message['user'] ?? $message['bot_id'] ?? '');
        $botId = (string)($message['bot_id'] ?? '');
        $appId = (string)(Hash::get($message, 'bot_profile.app_id') ?? $message['app_id'] ?? '');
        $raw = (string)($message['text'] ?? '');
        $markdown = new Markdown();

        return new InboundEnvelope(
            $target,
            new UserRef(
                $userId,
                (string)($message['username'] ?? ''),
                isset($message['username']) ? (string)$message['username'] : null,
                $botId !== '',
                $this->isSelf($userId, $botId, $appId, $authorizedUserId),
            ),
            $markdown->parse($raw),
            $raw,
            eventId: $eventId,
            sentAt: $ts !== '' ? (float)$ts : null,
            editedAt: ($edited = (string)Hash::get($message, 'edited.ts', '')) !== '' ? (float)$edited : null,
            isMention: $isMention,
            isDirectMessage: $target->directMessage,
            attachments: $this->attachments($message),
            rawPayload: $message,
        );
    }

    /**
     * Message attachments.
     *
     * @param array<string, mixed> $message Slack message.
     * @return list<\Crustum\AiInteraction\Transport\Contract\AttachmentRef> Inbound attachments.
     */
    protected function attachments(array $message): array
    {
        $attachments = [];

        foreach ((array)($message['files'] ?? []) as $file) {
            if (
                !is_array($file)
                || ($file['url_private'] ?? '') === ''
                || in_array($file['mode'] ?? null, self::IGNORED_FILE_MODES, true)
            ) {
                continue;
            }

            $attachments[] = new AttachmentRef(
                (string)($file['id'] ?? '') !== '' ? (string)$file['id'] : null,
                (string)$file['url_private'],
                (string)($file['mimetype'] ?? 'application/octet-stream'),
                isset($file['name']) ? (string)$file['name'] : null,
                isset($file['size']) ? (int)$file['size'] : null,
            );
        }

        return $attachments;
    }

    /**
     * Reaction event.
     *
     * @param array<string, mixed> $event Slack event.
     * @param string $botUserId Bot user id.
     * @param bool $added Whether the reaction was added.
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope
     */
    protected function reactionEvent(array $event, string $botUserId, bool $added = true): InboundEnvelope
    {
        /** @var array<string, mixed> $item */
        $item = (array)($event['item'] ?? []);
        $ts = (string)($item['ts'] ?? '');
        $userId = (string)($event['user'] ?? '');

        return new InboundEnvelope(
            new Target((string)($item['channel'] ?? ''), $ts !== '' ? $ts : null, $this->isDirectMessage($event)),
            new UserRef($userId, isSelf: $userId !== '' && $userId === ($botUserId !== '' ? $botUserId : $this->botUserId)),
            '',
            '',
            eventId: isset($event['event_ts']) ? (string)$event['event_ts'] : null,
            rawPayload: $event,
            reaction: [
                'emoji' => (string)($event['reaction'] ?? ''),
                'added' => $added,
                'messageId' => $ts !== '' ? $ts : null,
            ],
        );
    }

    /**
     * Action events.
     *
     * Link buttons open a URL instead of answering, so they never become
     * actions.
     *
     * @param array<string, mixed> $payload Webhook payload.
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    protected function actionEvents(array $payload): array
    {
        /** @var array<string, mixed> $container */
        $container = (array)($payload['container'] ?? []);
        /** @var array<string, mixed> $message */
        $message = (array)($payload['message'] ?? []);
        $channel = (string)($payload['channel']['id'] ?? $container['channel_id'] ?? '');
        $messageId = $message['ts'] ?? $container['message_ts'] ?? null;
        $threadTs = $message['thread_ts'] ?? $container['thread_ts'] ?? $messageId;
        $target = new Target($channel, is_string($threadTs) ? $threadTs : null, $this->isDirectMessage($container));
        $user = $this->interactivityUser($payload);
        $envelopes = [];

        foreach ((array)($payload['actions'] ?? []) as $action) {
            if (!is_array($action)) {
                continue;
            }

            $actionId = (string)($action['action_id'] ?? '');

            if (str_starts_with($actionId, BlockKit::LINK_ACTION_PREFIX)) {
                continue;
            }

            $envelopes[] = new InboundEnvelope(
                $target,
                $user,
                '',
                '',
                eventId: isset($action['action_ts']) ? (string)$action['action_ts'] : null,
                rawPayload: $payload,
                action: [
                    'actionId' => $actionId,
                    'value' => $action['value'] ?? $action['selected_option']['value'] ?? null,
                    'messageId' => is_string($messageId) ? $messageId : null,
                ],
            );
        }

        return $envelopes;
    }

    /**
     * Command event.
     *
     * @param array<string, mixed> $payload Webhook payload.
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope
     */
    protected function commandEvent(array $payload): InboundEnvelope
    {
        return new InboundEnvelope(
            new Target((string)($payload['channel_id'] ?? '')),
            new UserRef(
                (string)($payload['user_id'] ?? ''),
                isset($payload['user_name']) ? (string)$payload['user_name'] : null,
            ),
            (string)($payload['text'] ?? ''),
            (string)($payload['text'] ?? ''),
            eventId: isset($payload['trigger_id']) ? (string)$payload['trigger_id'] : null,
            rawPayload: $payload,
            action: [
                'actionId' => ltrim((string)($payload['command'] ?? ''), '/'),
                'value' => (string)($payload['text'] ?? ''),
                'messageId' => null,
            ],
        );
    }

    /**
     * Interactivity user.
     *
     * @param array<string, mixed> $payload Webhook payload.
     * @return \Crustum\AiInteraction\Transport\Contract\UserRef
     */
    protected function interactivityUser(array $payload): UserRef
    {
        /** @var array<string, mixed> $user */
        $user = (array)($payload['user'] ?? []);

        return new UserRef(
            (string)($user['id'] ?? ''),
            isset($user['username']) ? (string)$user['username'] : null,
            isset($user['name']) ? (string)$user['name'] : null,
        );
    }

    /**
     * Whether the user is the bot itself.
     *
     * An explicit authorization wins; otherwise the known app and identity
     * decide. No HTTP happens here: unknown stays unknown.
     *
     * @param string $userId User id.
     * @param string $botId Bot id.
     * @param string $appId App id.
     * @param string $authorizedUserId Authorized user id.
     * @return bool
     */
    protected function isSelf(string $userId, string $botId, string $appId, string $authorizedUserId): bool
    {
        if ($authorizedUserId !== '') {
            return $userId === $authorizedUserId;
        }

        if ($appId !== '' && $appId === $this->appId) {
            return true;
        }

        return ($userId !== '' && $userId === $this->botUserId)
            || ($botId !== '' && $botId === $this->botId)
            || ($appId !== '' && $appId === $this->appId);
    }
}
