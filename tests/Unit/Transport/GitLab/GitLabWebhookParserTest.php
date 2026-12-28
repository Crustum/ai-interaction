<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\GitLab;

use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\GitLab\GitLabWebhookParser;

/**
 * GitLab webhook verification and normalization coverage.
 */
final class GitLabWebhookParserTest extends GitLabTransportTestCase
{
    public function testNormalizesAnIssueNoteIntoAMessageEnvelope(): void
    {
        $this->GitLabFake();

        [$envelope] = $this->parser->parse($this->transportPayload('gitlab/note_hook'));

        self::assertInstanceOf(InboundEnvelope::class, $envelope);
        self::assertSame('Any update on this?', $envelope->text);
        self::assertSame('5', $envelope->user->id);
        self::assertSame('acmejane', $envelope->user->username);
        self::assertFalse($envelope->user->isBot);
        self::assertFalse($envelope->user->isSelf);
        self::assertSame('acme/site', $envelope->target->channelId);
        self::assertSame('issue:42:abc123def456', $envelope->target->threadId);
        self::assertSame('create:acme/site:note:5001', $envelope->eventId);
        self::assertFalse($envelope->isMention);
        self::assertNull($envelope->editedAt);
        self::assertSame('2026-01-02 09:00', gmdate('Y-m-d H:i', (int)$envelope->sentAt));
    }

    public function testIgnoresTopLevelMergeRequestDeliveries(): void
    {
        $this->GitLabFake();

        self::assertSame([], $this->parser->parse($this->transportPayload('gitlab/merge_request_hook')));
    }

    public function testNormalizesAnEditedNoteIntoAnUpdatedEnvelope(): void
    {
        $this->GitLabFake();

        $payload = $this->transportPayload('gitlab/note_hook');
        $payload['object_attributes']['action'] = 'update';
        $payload['object_attributes']['updated_at'] = '2026-01-02T09:30:00Z';

        [$envelope] = $this->parser->parse($payload);

        self::assertNotNull($envelope->editedAt);
        self::assertSame('2026-01-02 09:30', gmdate('Y-m-d H:i', (int)$envelope->editedAt));
        self::assertSame('update:acme/site:note:5001:2026-01-02T09:30:00Z', $envelope->eventId);
    }

    public function testFiltersSystemInternalAndConfidentialNotes(): void
    {
        $this->GitLabFake();

        $payload = $this->transportPayload('gitlab/note_hook');

        $system = $payload;
        $system['object_attributes']['system'] = true;

        $internal = $payload;
        $internal['object_attributes']['internal'] = true;

        $confidential = $payload;
        $confidential['object_attributes']['confidential'] = true;

        $commit = $payload;
        $commit['object_attributes']['noteable_type'] = 'Commit';

        self::assertSame([], $this->parser->parse($system));
        self::assertSame([], $this->parser->parse($internal));
        self::assertSame([], $this->parser->parse($confidential));
        self::assertSame([], $this->parser->parse($commit));
        self::assertSame([], $this->parser->parse(['object_kind' => 'note']));
    }

    public function testDetectsMentionsOutsideCodeAndQuotes(): void
    {
        $this->GitLabFake();

        $payload = $this->transportPayload('gitlab/note_hook');
        $payload['object_attributes']['note'] = 'Hey @demobot can you look?';

        [$mention] = $this->parser->parse($payload);

        $payload['object_attributes']['note'] = 'Hey `@demobot` can you look?';

        [$code] = $this->parser->parse($payload);

        self::assertTrue($mention->isMention);
        self::assertFalse($code->isMention);
    }

    public function testNormalizesAwardEmojiIntoAReactionEnvelope(): void
    {
        $this->GitLabFake();

        [$envelope] = $this->parser->parse($this->transportPayload('gitlab/emoji_hook'));

        self::assertSame('thumbsup', $envelope->reaction['emoji']);
        self::assertTrue($envelope->reaction['added']);
        self::assertSame('note:5001', $envelope->reaction['messageId']);
        self::assertSame('emoji:award:acme/site:77', $envelope->eventId);
    }

    public function testRevokeEmojiCarriesADistinctEventIdFromAward(): void
    {
        $this->GitLabFake();

        $payload = $this->transportPayload('gitlab/emoji_hook');

        [$award] = $this->parser->parse($payload);

        $payload['object_attributes']['action'] = 'revoke';

        [$revoke] = $this->parser->parse($payload);

        self::assertFalse($revoke->reaction['added']);
        self::assertSame('emoji:revoke:acme/site:77', $revoke->eventId);
        self::assertNotSame($award->eventId, $revoke->eventId);
    }

    /**
     * Parser bound to a fresh client sharing the process cache.
     *
     * @return \Crustum\AiInteraction\Transport\GitLab\GitLabWebhookParser
     */
    protected function newParser(): GitLabWebhookParser
    {
        return new GitLabWebhookParser($this->newClient());
    }
}
