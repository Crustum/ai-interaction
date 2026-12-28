<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\GitLab;

use Cake\Utility\Hash;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Contract\Target;

/**
 * GitLab webhook parser.
 *
 * Turns Note Hook and Emoji Hook deliveries into neutral envelopes with
 * `Target{channelId: project, threadId: mr|issue:iid[:discussion]}`:
 *
 * - created notes arrive as plain envelopes, edited notes carry editedAt;
 * - system, internal, confidential, commit, and snippet notes are filtered;
 * - top-level merge request and issue deliveries without a note yield none;
 * - award emojis arrive as reaction envelopes.
 */
class GitLabWebhookParser
{
    /**
     * Create a new webhook parser.
     *
     * @param \Crustum\AiInteraction\Transport\GitLab\GitLabClient $client GitLab client
     */
    public function __construct(
        protected readonly GitLabClient $client,
    ) {
    }

    /**
     * Whether the webhook delivery verifies.
     *
     * @param string $body Raw webhook body
     * @param string $webhookId Webhook id header value
     * @param string $timestamp Webhook timestamp header value
     * @param string $signature Signature header value
     * @param string $tokenHeader Secret token header value
     * @return bool
     */
    public function verify(string $body, string $webhookId, string $timestamp, string $signature, string $tokenHeader): bool
    {
        return $this->client->verify($body, $webhookId, $timestamp, $signature, $tokenHeader);
    }

    /**
     * Envelopes for the payload.
     *
     * @param array<string, mixed> $payload Webhook payload
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    public function parse(array $payload): array
    {
        $kind = (string)($payload['object_kind'] ?? '');

        if ($kind === 'emoji' || isset($payload['event_name']) && $payload['event_name'] === 'emoji') {
            return $this->emojiEvents($payload);
        }

        if ($kind !== 'note') {
            return [];
        }

        /** @var array<string, mixed> $attributes */
        $attributes = is_array($payload['object_attributes'] ?? null) ? $payload['object_attributes'] : [];

        if (($attributes['system'] ?? false) === true) {
            return [];
        }

        if (($attributes['internal'] ?? false) === true) {
            return [];
        }

        if (($attributes['confidential'] ?? false) === true) {
            return [];
        }

        $noteable = (string)($attributes['noteable_type'] ?? '');

        if (!in_array($noteable, ['Issue', 'MergeRequest'], true)) {
            return [];
        }

        $action = (string)($attributes['action'] ?? 'create');

        if (!in_array($action, ['create', 'update'], true)) {
            return [];
        }

        $project = (string)Hash::get($payload, 'project.path_with_namespace', '');

        if ($project === '') {
            return [];
        }

        $thread = $this->thread($payload, $noteable, $attributes);

        if ($thread === null) {
            return [];
        }

        $text = (string)($attributes['note'] ?? '');
        $target = new Target($project, $thread);

        if ($action === 'create' && trim($text) === '') {
            return [];
        }

        $user = is_array($payload['user'] ?? null) ? $payload['user'] : [];
        $eventId = $action . ':' . $project . ':note:' . ($attributes['id'] ?? '');

        if ($action === 'update') {
            $eventId .= ':' . ($attributes['updated_at'] ?? '');
        }

        $createdAt = (string)($attributes['created_at'] ?? '');
        $updatedAt = (string)($attributes['updated_at'] ?? '');

        return [new InboundEnvelope(
            target: $target,
            user: $this->client->userRef($user),
            text: $text,
            raw: $text,
            eventId: $eventId,
            sentAt: $createdAt === '' ? null : $this->client->timestamp($createdAt),
            editedAt: $action === 'update' && $updatedAt !== '' && $updatedAt !== $createdAt ? $this->client->timestamp($updatedAt) : null,
            isMention: $this->client->isMention($text),
            isDirectMessage: false,
            rawPayload: $payload,
        )];
    }

    /**
     * Thread identifier for the note.
     *
     * @param array<string, mixed> $payload Webhook payload
     * @param string $noteable Noteable type
     * @param array<string, mixed> $attributes Note attributes
     * @return string|null
     */
    protected function thread(array $payload, string $noteable, array $attributes): ?string
    {
        $type = $noteable === 'MergeRequest' ? GitLabClient::MERGE_REQUEST : GitLabClient::ISSUE;
        $holder = $noteable === 'MergeRequest' ? 'merge_request' : 'issue';

        /** @var array<string, mixed> $resource */
        $resource = is_array($payload[$holder] ?? null) ? $payload[$holder] : [];
        $iid = (string)($resource['iid'] ?? $attributes['noteable_iid'] ?? '');

        if ($iid === '') {
            return null;
        }

        /** @var array<string, mixed>|null $discussion */
        $discussion = is_array($payload['discussion'] ?? null) ? $payload['discussion'] : null;
        $discussionId = is_array($discussion) ? (string)($discussion['id'] ?? '') : '';

        return $discussionId === '' ? $type . ':' . $iid : $type . ':' . $iid . ':' . $discussionId;
    }

    /**
     * Reaction envelopes for award emoji deliveries.
     *
     * @param array<string, mixed> $payload Webhook payload
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    protected function emojiEvents(array $payload): array
    {
        /** @var array<string, mixed> $attributes */
        $attributes = is_array($payload['object_attributes'] ?? null) ? $payload['object_attributes'] : [];
        $project = (string)Hash::get($payload, 'project.path_with_namespace', '');
        $name = (string)($attributes['name'] ?? '');

        if ($project === '' || $name === '') {
            return [];
        }

        /** @var array<string, mixed> $note */
        $note = is_array($payload['note'] ?? null) ? $payload['note'] : [];
        $noteId = (string)($note['id'] ?? $attributes['awardable_id'] ?? '');

        $user = is_array($payload['user'] ?? null) ? $payload['user'] : [];
        $action = ($attributes['action'] ?? 'award') === 'revoke' ? 'revoke' : 'award';

        return [new InboundEnvelope(
            target: new Target($project),
            user: $this->client->userRef($user),
            text: '',
            raw: '',
            eventId: 'emoji:' . $action . ':' . $project . ':' . ($attributes['id'] ?? $name),
            sentAt: $this->client->timestamp((string)($attributes['created_at'] ?? '')),
            isMention: false,
            isDirectMessage: false,
            rawPayload: $payload,
            reaction: [
                'emoji' => $name,
                'added' => $action !== 'revoke',
                'messageId' => $noteId === '' ? null : 'note:' . $noteId,
            ],
        )];
    }
}
