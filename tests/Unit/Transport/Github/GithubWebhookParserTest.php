<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Github;

use Cake\Chronos\Chronos;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Github\GithubException;
use Crustum\AiInteraction\Transport\Github\GithubWebhookParser;

/**
 * GitHub webhook verification and normalization coverage.
 *
 * Ports AiDialog Feature/Driver/Github/VerificationTest and
 * NormalizationTest. Webhook payloads become neutral envelopes: created
 * deliveries arrive plain, edits carry editedAt, and deletes arrive with
 * empty text.
 */
final class GithubWebhookParserTest extends GithubTransportTestCase
{
    public function testVerifiesTheGithubWebhookSignatureWithATimingSafeComparison(): void
    {
        $content = '{"zen":"Keep it logically awesome."}';
        $client = $this->newClient(['webhookSecret' => 'shh']);

        self::assertTrue($client->verify($content, 'sha256=' . hash_hmac('sha256', $content, 'shh')));
        self::assertFalse($client->verify($content, 'sha256=' . hash_hmac('sha256', $content, 'nope')));
        self::assertFalse($client->verify($content, ''));
    }

    public function testRejectsGithubWebhooksWhenNoSecretIsConfigured(): void
    {
        self::assertFalse($this->newClient()->verify('{}', 'sha256=' . hash_hmac('sha256', '{}', '')));
    }

    public function testNormalizesAnIssueCommentIntoAMessageEnvelope(): void
    {
        $this->githubFake();

        [$envelope] = $this->parser->parse($this->transportPayload('github/issue_comment'));

        self::assertInstanceOf(InboundEnvelope::class, $envelope);
        self::assertSame('Any update on this?', $envelope->text);
        self::assertSame('acmejane', $envelope->user->id);
        self::assertSame('acmejane', $envelope->user->username);
        self::assertFalse($envelope->user->isBot);
        self::assertFalse($envelope->user->isSelf);
        self::assertSame('acme/site', $envelope->target->channelId);
        self::assertSame('42', $envelope->target->threadId);
        self::assertSame('created:acme/site:comment:5001', $envelope->eventId);
        self::assertFalse($envelope->isMention);
        self::assertNull($envelope->editedAt);
        self::assertSame('2026-01-02 09:00', gmdate('Y-m-d H:i', (int)$envelope->sentAt));
    }

    public function testNormalizesANewlyOpenedIssueIntoAnEnvelopeForItsBody(): void
    {
        $this->githubFake();

        [$envelope] = $this->parser->parse($this->transportPayload('github/issue_opened'));

        self::assertInstanceOf(InboundEnvelope::class, $envelope);
        self::assertSame('It happens on every release.', $envelope->text);
        self::assertSame('created:acme/site:issue:42', $envelope->eventId);
        self::assertSame('42', $envelope->target->threadId);
    }

    public function testNormalizesAPullRequestReviewCommentIntoItsOwnReviewThread(): void
    {
        $this->githubFake();

        [$envelope] = $this->parser->parse($this->transportPayload('github/review_comment'));

        self::assertInstanceOf(InboundEnvelope::class, $envelope);
        self::assertSame('17:review:7001', $envelope->target->threadId);
        self::assertSame('created:acme/site:review_comment:7002', $envelope->eventId);
        self::assertTrue($envelope->isMention);
    }

    public function testThreadsAFreshReviewCommentUnderItself(): void
    {
        $this->githubFake();

        $payload = $this->transportPayload('github/review_comment');
        unset($payload['comment']['in_reply_to_id']);

        [$envelope] = $this->parser->parse($payload);

        self::assertSame('17:review:7002', $envelope->target->threadId);
    }

    public function testDetectsMentionsOfTheAppSlugWithALoginBoundary(): void
    {
        $this->githubFake();

        $payload = $this->transportPayload('github/issue_comment');
        $payload['comment']['body'] = 'Hey @DEMOBOT[bot] can you look?';

        [$mention] = $this->parser->parse($payload);

        $payload['comment']['body'] = 'Hey @demobot can you look?';

        [$handle] = $this->parser->parse($payload);

        $payload['comment']['body'] = 'Hey @demobot-staging can you look?';

        [$other] = $this->parser->parse($payload);

        $payload['comment']['body'] = 'Mail support@demobot.example instead.';

        [$address] = $this->parser->parse($payload);

        self::assertTrue($mention->isMention);
        self::assertTrue($handle->isMention);
        self::assertFalse($other->isMention);
        self::assertFalse($address->isMention);
    }

    public function testCachesTheBotLoginAcrossClientInstances(): void
    {
        $this->githubFake();

        $payload = $this->transportPayload('github/issue_comment');
        $payload['comment']['user'] = ['login' => 'demobot[bot]', 'type' => 'Bot'];

        [$own] = $this->parser->parse($payload);
        [$again] = $this->newParser()->parse($payload);

        self::assertTrue($own->user->isSelf);
        self::assertTrue($own->user->isBot);
        self::assertTrue($again->user->isSelf);

        self::assertCount(1, collection($this->history)->filter(fn($request): bool => (string)$request->getUri() === 'https://api.github.com/app')->toList());
    }

    public function testRefusesToNormalizeCommentsWhenTheAppCannotBeResolved(): void
    {
        $this->githubFake([['GET', 'https://api.github.com/app', $this->githubJson([])]]);

        $this->expectException(GithubException::class);
        $this->expectExceptionMessage('GitHub did not resolve the App slug. Check the [app_id] and [private_key] connection options.');

        $this->parser->parse($this->transportPayload('github/issue_comment'));
    }

    public function testNormalizesAnEditedCommentIntoAnUpdatedEnvelope(): void
    {
        $this->githubFake();

        $payload = $this->transportPayload('github/issue_comment');
        $payload['action'] = 'edited';
        $payload['comment']['updated_at'] = '2026-01-02T09:30:00Z';

        [$envelope] = $this->parser->parse($payload);

        self::assertNotNull($envelope->editedAt);
        self::assertSame('2026-01-02 09:30', gmdate('Y-m-d H:i', (int)$envelope->editedAt));
        self::assertSame('42', $envelope->target->threadId);
        self::assertSame('edited:acme/site:comment:5001:2026-01-02T09:30:00Z', $envelope->eventId);
    }

    public function testNormalizesADeletedCommentIntoAnEmptyEnvelope(): void
    {
        $this->githubFake();

        Chronos::setTestNow(Chronos::parse('2026-03-04 15:00:00', 'UTC'));

        $payload = $this->transportPayload('github/issue_comment');
        $payload['action'] = 'deleted';

        [$envelope] = $this->parser->parse($payload);

        Chronos::setTestNow();

        self::assertSame('', $envelope->text);
        self::assertSame('deleted:acme/site:comment:5001', $envelope->eventId);
        self::assertSame('acmejane', $envelope->user->id);
        self::assertSame('2026-03-04 15:00', gmdate('Y-m-d H:i', (int)$envelope->sentAt));
        self::assertSame('deleted', $envelope->rawPayload['action'] ?? null);
    }

    public function testIgnoresGithubDeliveriesItDoesNotHandle(): void
    {
        $this->githubFake();

        $comment = $this->transportPayload('github/issue_comment');

        self::assertSame([], $this->parser->parse(['zen' => 'Keep it logically awesome.']));
        self::assertSame([], $this->parser->parse([...$comment, 'action' => 'labeled', 'comment' => []]));
        self::assertSame([], $this->parser->parse([...$comment, 'action' => 'pinned']));
        self::assertSame([], $this->parser->parse([...$comment, 'issue' => ['title' => 'No number']]));
        self::assertSame([], $this->parser->parse([...$this->transportPayload('github/issue_opened'), 'action' => 'closed']));
    }

    public function testIgnoresAnEditThatLeftTheIssueOrPullRequestBodyAlone(): void
    {
        $this->githubFake();

        $opened = $this->transportPayload('github/issue_opened');

        self::assertSame([], $this->parser->parse([...$opened, 'action' => 'edited', 'changes' => ['title' => ['from' => 'Old title']]]));
        self::assertSame([], $this->parser->parse([
            ...$opened,
            'action' => 'edited',
            'changes' => ['body' => ['from' => 'Old body']],
            'review' => ['id' => 9001, 'body' => 'Looks good.'],
        ]));
    }

    public function testGivesEveryEditOfOneCommentItsOwnEventIdentifier(): void
    {
        $this->githubFake();

        $payload = $this->transportPayload('github/issue_comment');
        $payload['action'] = 'edited';
        $payload['changes'] = ['body' => ['from' => 'Any update?']];

        $payload['comment']['updated_at'] = '2026-01-02T09:30:00Z';
        [$first] = $this->parser->parse($payload);

        $payload['comment']['updated_at'] = '2026-01-02T09:45:00Z';
        [$second] = $this->parser->parse($payload);

        self::assertSame('edited:acme/site:comment:5001:2026-01-02T09:30:00Z', $first->eventId);
        self::assertNotSame($first->eventId, $second->eventId);
    }

    public function testScopesEventIdentifiersToTheRepositorySoEqualIssueNumbersNeverCollide(): void
    {
        $this->githubFake();

        $opened = $this->transportPayload('github/issue_opened');

        [$first] = $this->parser->parse($opened);
        [$second] = $this->parser->parse([...$opened, 'repository' => ['full_name' => 'acme/docs']]);

        self::assertSame('created:acme/site:issue:42', $first->eventId);
        self::assertSame('created:acme/docs:issue:42', $second->eventId);
    }

    public function testReadsAWebhookDeliveredAsFormData(): void
    {
        $this->githubFake();

        [$envelope] = $this->parser->parse(['payload' => (string)json_encode($this->transportPayload('github/issue_comment'))]);

        self::assertInstanceOf(InboundEnvelope::class, $envelope);
        self::assertSame('created:acme/site:comment:5001', $envelope->eventId);
    }

    public function testNormalizesANewlyOpenedPullRequestIntoAnEnvelopeForItsBody(): void
    {
        $this->githubFake();

        $payload = $this->transportPayload('github/issue_opened');
        $payload['pull_request'] = [...$payload['issue'], 'number' => 17, 'body' => 'Adds the GitHub driver.'];
        unset($payload['issue']);

        [$envelope] = $this->parser->parse($payload);

        self::assertInstanceOf(InboundEnvelope::class, $envelope);
        self::assertSame('Adds the GitHub driver.', $envelope->text);
        self::assertSame('created:acme/site:issue:17', $envelope->eventId);
        self::assertSame('17', $envelope->target->threadId);
    }

    public function testNormalizesAnEditedIssueBodyIntoAnUpdatedEnvelope(): void
    {
        $this->githubFake();

        $payload = $this->transportPayload('github/issue_opened');
        $payload['action'] = 'edited';
        $payload['changes'] = ['body' => ['from' => 'It happens sometimes.']];
        $payload['issue']['updated_at'] = '2026-01-01T11:00:00Z';

        [$envelope] = $this->parser->parse($payload);

        self::assertStringContainsString('issue:42', (string)$envelope->eventId);
        self::assertNotNull($envelope->editedAt);
    }

    public function testNormalizesADeletedIssueIntoAnEmptyEnvelopeForItsBody(): void
    {
        $this->githubFake();

        [$envelope] = $this->parser->parse([...$this->transportPayload('github/issue_opened'), 'action' => 'deleted']);

        self::assertSame('', $envelope->text);
        self::assertSame('deleted:acme/site:issue:42', $envelope->eventId);
    }

    public function testIgnoresAReviewCommentWithoutAPullRequestNumber(): void
    {
        $this->githubFake();

        $payload = $this->transportPayload('github/review_comment');
        $payload['pull_request'] = ['title' => 'No number'];

        self::assertSame([], $this->parser->parse($payload));
    }

    /**
     * Parser bound to a fresh client sharing the process cache.
     *
     * @return \Crustum\AiInteraction\Transport\Github\GithubWebhookParser
     */
    protected function newParser(): GithubWebhookParser
    {
        return new GithubWebhookParser($this->newClient());
    }
}
