<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\GitLab;

use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\Text;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\GitLab\GitLabException;
use Crustum\AiInteraction\Transport\GitLab\GitLabRequestException;
use Psr\Http\Message\RequestInterface;

/**
 * GitLab send, edit, delete, reaction, channel, user, and history coverage.
 */
final class GitLabClientTest extends GitLabTransportTestCase
{
    public function testPostsANoteOnTheIssueBehindAThread(): void
    {
        $this->GitLabFake([['POST', 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes', $this->GitLabJson(['id' => 5002])]]);

        $sent = $this->client->sendRaw($this->target(), '**Shipped.**');

        self::assertSame('note:5002', $sent->id);

        $request = collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes')->first();

        self::assertSame('POST', $request->getMethod());
        self::assertSame('**Shipped.**', $this->httpJsonBody($request)['body'] ?? null);
        self::assertSame('glpat-test', $request->getHeaderLine('PRIVATE-TOKEN'));
    }

    public function testPostsANoteOnAMergeRequest(): void
    {
        $this->GitLabFake([['POST', 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/merge_requests/17/notes', $this->GitLabJson(['id' => 7003])]]);

        $sent = $this->client->send($this->target('acme/site', 'mr:17'), OutboundMessage::text('On it.'));

        self::assertSame('note:7003', $sent->id);
    }

    public function testRendersACardAsGitLabFlavoredMarkdown(): void
    {
        $this->GitLabFake([['POST', 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes', $this->GitLabJson(['id' => 5003])]]);

        $card = Card::new('Deploy finished')->withSubtitle('production')->add(Text::new('Took 42 seconds.'));

        $this->client->send($this->target(), OutboundMessage::card($card));

        $request = collection($this->history)->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), '/issues/42/notes'))->first();

        self::assertSame("**Deploy finished**\n\n_production_\n\nTook 42 seconds.", $this->httpJsonBody($request)['body'] ?? null);
    }

    public function testRefusesToSendWithoutAnIssueOrMergeRequest(): void
    {
        $this->GitLabFake();

        $this->expectException(GitLabException::class);
        $this->expectExceptionMessage('GitLab messages require an issue or merge request thread.');

        try {
            $this->client->send($this->target('acme/site', null), OutboundMessage::text('Hello'));
        } finally {
            self::assertSame([], $this->history);
        }
    }

    public function testRefusesToSendAnEmptyNote(): void
    {
        $this->GitLabFake();

        $this->expectException(GitLabException::class);
        $this->expectExceptionMessage('GitLab rejects empty notes.');

        try {
            $this->client->sendRaw($this->target(), '   ');
        } finally {
            self::assertSame([], $this->history);
        }
    }

    public function testEditsANote(): void
    {
        $this->GitLabFake([['PUT', 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes/5001', $this->GitLabJson(['id' => 5001])]]);

        $this->client->edit($this->target(), 'note:5001', OutboundMessage::text('Updated.'));

        $request = collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes/5001')->first();

        self::assertSame('PUT', $request?->getMethod());
        self::assertSame('Updated.', $this->httpJsonBody($request)['body'] ?? null);
    }

    public function testDeletesANote(): void
    {
        $this->GitLabFake([['DELETE', 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes/5001', $this->GitLabJson([], 204)]]);

        $this->client->delete($this->target(), 'note:5001');

        $request = collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes/5001')->first();

        self::assertSame('DELETE', $request?->getMethod());
    }

    public function testAddsAnAwardEmoji(): void
    {
        $this->GitLabFake([['POST', 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes/5001/award_emoji', $this->GitLabJson(['id' => 1])]]);

        $this->client->addReaction($this->target(), 'note:5001', 'thumbsup');

        $request = collection($this->history)->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), '/award_emoji'))->first();

        self::assertSame('thumbsup', $this->httpJsonBody($request)['name'] ?? null);
    }

    public function testRemovesOnlyTheAwardEmojiTheBotLeftItself(): void
    {
        $this->GitLabFake([
            ['GET', 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes/5001/award_emoji', $this->GitLabJson([
                ['id' => 11, 'name' => 'thumbsup', 'user' => ['id' => 5, 'username' => 'acmejane']],
                ['id' => 13, 'name' => 'thumbsup', 'user' => ['id' => 1, 'username' => 'demobot']],
            ])],
            ['DELETE', 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes/5001/award_emoji/13', $this->GitLabJson([], 204)],
        ]);

        $this->client->removeReaction($this->target(), 'note:5001', 'thumbsup');

        $deletes = collection($this->history)->filter(fn(RequestInterface $request): bool => $request->getMethod() === 'DELETE')->toList();

        self::assertCount(1, $deletes);
        self::assertSame('https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes/5001/award_emoji/13', (string)$deletes[0]->getUri());
    }

    public function testReportsRejectedGitLabApiCalls(): void
    {
        $this->GitLabFake([['POST', 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes', $this->GitLabJson(['message' => 'Not Found'], 404)]]);

        $this->expectException(GitLabRequestException::class);
        $this->expectExceptionMessage('GitLab API call [POST projects/acme%2Fsite/issues/42/notes] failed with status [404] and error [Not Found].');

        $this->client->send($this->target(), OutboundMessage::text('Hello'));
    }

    public function testResolvesProjectMetadataForAThreadChannel(): void
    {
        $this->GitLabFake();

        $channel = $this->client->getChannel('acme/site');

        self::assertSame('acme/site', $channel->id);
        self::assertSame('site', $channel->name);
        self::assertFalse($channel->isDirectMessage);
    }

    public function testReturnsNothingForAProjectGitLabCannotFind(): void
    {
        $this->GitLabFake([['GET', 'https://gitlab.example.com/api/v4/projects/acme%2Fnope', $this->GitLabJson(['message' => 'Not Found'], 404)]]);

        self::assertNull($this->client->findChannel('acme/nope'));
    }

    public function testMentionsGitLabUsersByUsername(): void
    {
        self::assertSame('@acmejane', $this->client->mention('@acmejane'));
        self::assertSame('@acmejane', $this->client->mention('acmejane'));
    }
}
