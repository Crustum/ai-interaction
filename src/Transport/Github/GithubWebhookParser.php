<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Github;

use Cake\Chronos\Chronos;
use Cake\Utility\Hash;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Contract\Target;

/**
 * GitHub webhook parser.
 *
 * Turns webhook deliveries into neutral envelopes with
 * `Target{channelId: repo, threadId: number[:review:reply]}`:
 *
 * - created comments, issues, and pull requests arrive as plain envelopes;
 * - edited deliveries carry `editedAt`, which marks them as updates;
 * - deleted deliveries arrive with empty text; the original payload stays
 *   available under `rawPayload` (`rawPayload['action'] === 'deleted'`).
 */
class GithubWebhookParser
{
    /**
     * Create a new webhook parser.
     *
     * @param \Crustum\AiInteraction\Transport\Github\GithubClient $client GitHub client
     */
    public function __construct(
        protected readonly GithubClient $client,
    ) {
    }

    /**
     * Envelopes for the payload.
     *
     * @param array<string, mixed> $payload Webhook payload
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    public function parse(array $payload): array
    {
        if (isset($payload['payload']) && is_string($payload['payload'])) {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($payload['payload'], true) ?? [];
        }

        $repository = (string)Hash::get($payload, 'repository.full_name', '');

        if ($repository === '') {
            return [];
        }

        if (isset($payload['installation']['id'])) {
            $this->client->rememberInstallation($repository, (string)$payload['installation']['id']);
        }

        if (isset($payload['comment'], $payload['issue']) && is_array($payload['comment'])) {
            return $this->commentEvents($repository, $payload, GithubClient::COMMENT);
        }

        if (isset($payload['comment'], $payload['pull_request']) && is_array($payload['comment'])) {
            return $this->commentEvents($repository, $payload, GithubClient::REVIEW_COMMENT);
        }

        return $this->bodyEvents($repository, $payload);
    }

    /**
     * Comment events.
     *
     * @param string $repository Repository full name
     * @param array<string, mixed> $payload Webhook payload
     * @param string $type Comment type
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    protected function commentEvents(string $repository, array $payload, string $type): array
    {
        $number = (string)Hash::get($payload, $type === GithubClient::COMMENT ? 'issue.number' : 'pull_request.number', '');
        /** @var array<string, mixed> $comment */
        $comment = is_array($payload['comment'] ?? null) ? $payload['comment'] : [];
        $id = (string)($comment['id'] ?? '');

        if ($number === '' || $id === '') {
            return [];
        }

        $threadId = $type === GithubClient::COMMENT
            ? $number
            : $number . ':' . GithubClient::REVIEW_THREAD . ':' . ($comment['in_reply_to_id'] ?? $id);

        return $this->messageEvents(
            $comment,
            new Target($repository, $threadId),
            $this->client->messageId($type, $id),
            (string)($payload['action'] ?? ''),
            $payload,
        );
    }

    /**
     * Body events.
     *
     * @param string $repository Repository full name
     * @param array<string, mixed> $payload Webhook payload
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    protected function bodyEvents(string $repository, array $payload): array
    {
        /** @var array<string, mixed> $issue */
        $issue = is_array($payload['issue'] ?? null) ? $payload['issue'] : (is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : []);
        $number = (string)($issue['number'] ?? '');
        $action = (string)($payload['action'] ?? '');

        if ($number === '' || !in_array($action, ['opened', 'edited', 'deleted'], true)) {
            return [];
        }

        if ($action === 'edited' && (!isset($payload['changes']['body']) || isset($payload['review']))) {
            return [];
        }

        return $this->messageEvents(
            $issue,
            new Target($repository, $number),
            $this->client->messageId(GithubClient::ISSUE, $number),
            $action === 'opened' ? 'created' : $action,
            $payload,
        );
    }

    /**
     * Message events.
     *
     * @param array<string, mixed> $item Issue or comment payload
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $messageId Message id
     * @param string $action Webhook action
     * @param array<string, mixed> $payload Webhook payload
     * @return list<\Crustum\AiInteraction\Transport\Contract\InboundEnvelope>
     */
    protected function messageEvents(array $item, Target $target, string $messageId, string $action, array $payload): array
    {
        $eventId = $action . ':' . $target->channelId . ':' . $messageId . ($action === 'edited' ? ':' . ($item['updated_at'] ?? '') : '');

        if ($action === 'deleted') {
            return [new InboundEnvelope(
                target: $target,
                user: $this->client->userRef(is_array($item['user'] ?? null) ? $item['user'] : []),
                text: '',
                raw: '',
                eventId: $eventId,
                sentAt: (float)Chronos::now('UTC')->getTimestamp(),
                rawPayload: $payload,
            )];
        }

        if (!in_array($action, ['created', 'edited'], true)) {
            return [];
        }

        $envelope = $this->message($item, $target, $messageId, $payload);

        return [new InboundEnvelope(
            target: $envelope->target,
            user: $envelope->user,
            text: $envelope->text,
            raw: $envelope->raw,
            eventId: $eventId,
            sentAt: $envelope->sentAt,
            editedAt: $envelope->editedAt,
            isMention: $envelope->isMention,
            isDirectMessage: $envelope->isDirectMessage,
            rawPayload: $envelope->rawPayload,
        )];
    }

    /**
     * Inbound envelope.
     *
     * @param array<string, mixed> $item Issue or comment payload
     * @param \Crustum\AiInteraction\Transport\Contract\Target $target Message target
     * @param string $messageId Message id
     * @param array<string, mixed> $payload Webhook payload
     * @return \Crustum\AiInteraction\Transport\Contract\InboundEnvelope
     */
    protected function message(array $item, Target $target, string $messageId, array $payload): InboundEnvelope
    {
        $text = (string)($item['body'] ?? '');
        $createdAt = (string)($item['created_at'] ?? '');
        $updatedAt = (string)($item['updated_at'] ?? '');
        $user = is_array($item['user'] ?? null) ? $item['user'] : [];

        /** @var array<string, mixed> $user */
        return new InboundEnvelope(
            target: $target,
            user: $this->client->userRef($user),
            text: $text,
            raw: $text,
            sentAt: $this->client->timestamp($createdAt),
            editedAt: $updatedAt === '' || $updatedAt === $createdAt ? null : $this->client->timestamp($updatedAt),
            isMention: $this->client->isMention($text),
            rawPayload: $payload,
        );
    }
}
