<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Github;

use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\InvalidCardException;
use Crustum\AiInteraction\Card\Text;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Github\GithubException;
use Crustum\AiInteraction\Transport\Github\GithubRequestException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/**
 * GitHub send, edit, delete, reaction, channel, and user coverage.
 *
 * Ports AiDialog Feature/Driver/Github/SendingTest and the lookup sections
 * of ChannelTest. Card rendering moved to Format/Markdown; plain
 * OutboundMessage text is escaped while sendRaw() posts markdown as written.
 */
final class GithubClientTest extends GithubTransportTestCase
{
    public function testCommentsOnTheIssueBehindAThread(): void
    {
        $this->githubFake([['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson(['id' => 5002])]]);

        $sent = $this->client->sendRaw($this->target(), '**Shipped.**');

        self::assertSame('comment:5002', $sent->id);

        $request = collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://api.github.com/repos/acme/site/issues/42/comments')->first();

        self::assertSame('POST', $request?->getMethod());
        self::assertSame('**Shipped.**', $this->httpJsonBody($request)['body'] ?? null);
        self::assertSame('Bearer ghs_test', $request?->getHeaderLine('Authorization'));
        self::assertSame('2022-11-28', $request?->getHeaderLine('X-GitHub-Api-Version'));
    }

    public function testRepliesInsideAPullRequestReviewThread(): void
    {
        $this->githubFake([['POST', 'https://api.github.com/repos/acme/site/pulls/17/comments/7001/replies', $this->githubJson(['id' => 7003])]]);

        $sent = $this->client->send($this->target('acme/site', '17:review:7001'), OutboundMessage::text('On it.'));

        self::assertSame('review_comment:7003', $sent->id);

        $request = collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://api.github.com/repos/acme/site/pulls/17/comments/7001/replies')->first();

        self::assertSame('On it.', $this->httpJsonBody($request)['body'] ?? null);
    }

    public function testRendersACardAsGithubFlavoredMarkdown(): void
    {
        $this->githubFake([['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson(['id' => 5003])]]);

        $card = Card::new('Deploy finished')->withSubtitle('production')->add(Text::new('Took 42 seconds.'));

        $this->client->send($this->target(), OutboundMessage::card($card));

        $request = collection($this->history)->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), '/issues/42/comments'))->first();

        self::assertSame("**Deploy finished**\n\n_production_\n\nTook 42 seconds.", $this->httpJsonBody($request)['body'] ?? null);
    }

    public function testRefusesToCommentWithoutAnIssueOrPullRequest(): void
    {
        $this->githubFake();

        $this->expectException(GithubException::class);
        $this->expectExceptionMessage('GitHub messages require an issue or pull request thread.');

        try {
            $this->client->send($this->target('acme/site', null), OutboundMessage::text('Hello'));
        } finally {
            self::assertSame([], $this->history);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function editCases(): array
    {
        return [
            'issue comment' => ['comment:5001', 'https://api.github.com/repos/acme/site/issues/comments/5001'],
            'review comment' => ['review_comment:7002', 'https://api.github.com/repos/acme/site/pulls/comments/7002'],
            'issue body' => ['issue:42', 'https://api.github.com/repos/acme/site/issues/42'],
        ];
    }

    #[DataProvider('editCases')]
    public function testEditsEveryKindOfGithubComment(string $messageId, string $url): void
    {
        $this->githubFake([['PATCH', $url, $this->githubJson(['id' => 1])]]);

        $this->client->edit($this->target(), $messageId, OutboundMessage::text('Updated.'));

        $request = collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === $url)->first();

        self::assertSame('PATCH', $request?->getMethod());
        self::assertSame('Updated.', $this->httpJsonBody($request)['body'] ?? null);
    }

    public function testRefusesToWorkWithAMessageIdentifierItDidNotIssue(): void
    {
        $this->githubFake();

        $this->expectException(GithubException::class);
        $this->expectExceptionMessage('Unable to resolve the GitHub comment [5001].');

        $this->client->edit($this->target(), '5001', OutboundMessage::text('Updated.'));
    }

    public function testDeletesAComment(): void
    {
        $this->githubFake([['DELETE', 'https://api.github.com/repos/acme/site/issues/comments/5001', $this->githubJson([], 204)]]);

        $this->client->delete($this->target(), 'comment:5001');

        $request = collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://api.github.com/repos/acme/site/issues/comments/5001')->first();

        self::assertSame('DELETE', $request?->getMethod());
    }

    public function testRefusesToDeleteAnIssueBody(): void
    {
        $this->githubFake();

        $this->expectException(GithubException::class);
        $this->expectExceptionMessage('GitHub cannot delete the body of an issue or pull request.');

        try {
            $this->client->delete($this->target(), 'issue:42');
        } finally {
            self::assertSame([], $this->history);
        }
    }

    public function testMapsReactionsOntoTheGithubReactionContents(): void
    {
        $this->githubFake([
            ['POST', 'https://api.github.com/repos/acme/site/issues/comments/5001/reactions', $this->githubJson(['id' => 1])],
            ['POST', 'https://api.github.com/repos/acme/site/issues/42/reactions', $this->githubJson(['id' => 1])],
            ['POST', 'https://api.github.com/repos/acme/site/pulls/comments/7002/reactions', $this->githubJson(['id' => 1])],
        ]);

        $target = $this->target();

        $this->client->addReaction($target, 'comment:5001', 'confused');
        $this->client->addReaction($target, 'issue:42', 'hooray');
        $this->client->addReaction($target, 'review_comment:7002', '+1');

        self::assertSame([
            'https://api.github.com/repos/acme/site/issues/comments/5001/reactions|confused',
            'https://api.github.com/repos/acme/site/issues/42/reactions|hooray',
            'https://api.github.com/repos/acme/site/pulls/comments/7002/reactions|+1',
        ], collection($this->githubRequests())->map(fn(RequestInterface $request): string => $request->getUri() . '|' . ($this->httpJsonBody($request)['content'] ?? ''))->toList());
    }

    public function testRefusesReactionsGithubDoesNotOffer(): void
    {
        $this->githubFake();

        $this->expectException(GithubException::class);
        $this->expectExceptionMessage('GitHub only supports the reactions [+1, -1, laugh, confused, heart, hooray, rocket, eyes].');

        try {
            $this->client->addReaction($this->target(), 'comment:5001', 'fire');
        } finally {
            self::assertSame([], $this->history);
        }
    }

    public function testRemovesOnlyTheReactionTheBotLeftItself(): void
    {
        $this->githubFake([
            ['GET', 'https://api.github.com/repos/acme/site/issues/comments/5001/reactions?content=eyes&per_page=100&page=1', $this->githubJson([
                ['id' => 11, 'content' => 'eyes', 'user' => ['login' => 'acmejane']],
                ['id' => 12, 'content' => 'rocket', 'user' => ['login' => 'demobot[bot]']],
                ['id' => 13, 'content' => 'eyes', 'user' => ['login' => 'demobot[bot]']],
            ])],
            ['DELETE', 'https://api.github.com/repos/acme/site/issues/comments/5001/reactions/13', $this->githubJson([], 204)],
        ]);

        $this->client->removeReaction($this->target(), 'comment:5001', 'eyes');

        $deletes = collection($this->history)->filter(fn(RequestInterface $request): bool => $request->getMethod() === 'DELETE')->toList();

        self::assertCount(1, $deletes);
        self::assertSame('https://api.github.com/repos/acme/site/issues/comments/5001/reactions/13', (string)$deletes[0]->getUri());
    }

    public function testLeavesReactionsAloneWhenTheBotHasNotReacted(): void
    {
        $this->githubFake([
            ['GET', 'https://api.github.com/repos/acme/site/issues/comments/5001/reactions?content=eyes&per_page=100&page=1', $this->githubJson([['id' => 11, 'content' => 'eyes', 'user' => ['login' => 'acmejane']]])],
        ]);

        $this->client->removeReaction($this->target(), 'comment:5001', 'eyes');

        self::assertCount(1, $this->githubRequests());
    }

    public function testReportsRejectedGithubApiCalls(): void
    {
        $this->githubFake([['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson(['message' => 'Not Found'], 404)]]);

        $this->expectException(GithubRequestException::class);
        $this->expectExceptionMessage('GitHub API call [POST repos/acme/site/issues/42/comments] failed with status [404] and error [Not Found].');

        $this->client->send($this->target(), OutboundMessage::text('Hello'));
    }

    public function testReportsACommentGithubRejectsAsTooLongAsAnInvalidCard(): void
    {
        $this->githubFake([['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson([
            'message' => 'Validation Failed',
            'errors' => [['resource' => 'IssueComment', 'code' => 'unprocessable', 'field' => 'data', 'message' => 'Body is too long (maximum is 65536 characters)']],
        ], 422)]]);

        $this->expectException(InvalidCardException::class);
        $this->expectExceptionMessage('GitHub API call [POST repos/acme/site/issues/42/comments] rejected the message as too long.');

        $this->client->send($this->target(), OutboundMessage::card(Card::new('Approval required')));
    }

    public function testReportsOtherGithubValidationErrorsAsRejectedCalls(): void
    {
        $this->githubFake([['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson([
            'message' => 'Validation Failed',
            'errors' => [['resource' => 'IssueComment', 'code' => 'missing_field', 'field' => 'body']],
        ], 422)]]);

        $this->expectException(GithubRequestException::class);
        $this->expectExceptionMessage('failed with status [422]');

        $this->client->send($this->target(), OutboundMessage::text('Hello'));
    }

    public function testPostsPlainTextEscapedAndMarkdownAsWritten(): void
    {
        $this->githubFake([
            ['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson(['id' => 5004])],
            ['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson(['id' => 5005])],
        ]);

        $target = $this->target();

        $this->client->send($target, OutboundMessage::text('# Ping @acmejane about <details> & *more* [here](x)'));
        $this->client->sendRaw($target, 'Ping @acmejane about <details>');

        self::assertSame([
            '\\# Ping @&#8203;acmejane about \\<details\\> \\& \\*more\\* \\[here\\](x)',
            'Ping @acmejane about <details>',
        ], collection($this->githubRequests())->map(fn(RequestInterface $request): mixed => $this->httpJsonBody($request)['body'] ?? null)->toList());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function reactionContents(): array
    {
        return [
            'thumbs up' => ['+1'],
            'thumbs down' => ['-1'],
            'laugh' => ['laugh'],
            'confused' => ['confused'],
            'heart' => ['heart'],
            'hooray' => ['hooray'],
            'rocket' => ['rocket'],
            'eyes' => ['eyes'],
        ];
    }

    #[DataProvider('reactionContents')]
    public function testPassesEveryGithubReactionContentThrough(string $content): void
    {
        $this->githubFake([['POST', 'https://api.github.com/repos/acme/site/issues/comments/5001/reactions', $this->githubJson(['id' => 1])]]);

        $this->client->addReaction($this->target(), 'comment:5001', $content);

        $request = collection($this->history)->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), '/reactions'))->first();

        self::assertSame($content, $this->httpJsonBody($request)['content'] ?? null);
    }

    public function testPagesThroughReactionsToFindTheOneTheBotLeft(): void
    {
        $this->githubFake([
            ['DELETE', 'https://api.github.com/repos/acme/site/issues/comments/5001/reactions/101', $this->githubJson([], 204)],
            ['GET', 'https://api.github.com/repos/acme/site/issues/comments/5001/reactions?content=eyes&per_page=100&page=1', $this->githubJson(collection(range(1, 100))
                ->map(fn(int $id): array => ['id' => $id, 'content' => 'eyes', 'user' => ['login' => 'acmejane']])
                ->toList())],
            ['GET', 'https://api.github.com/repos/acme/site/issues/comments/5001/reactions?content=eyes&per_page=100&page=2', $this->githubJson([['id' => 101, 'content' => 'eyes', 'user' => ['login' => 'Demobot[bot]']]])],
        ]);

        $this->client->removeReaction($this->target(), 'comment:5001', 'eyes');

        $deletes = collection($this->history)->filter(fn(RequestInterface $request): bool => $request->getMethod() === 'DELETE')->toList();

        self::assertCount(1, $deletes);
        self::assertSame('https://api.github.com/repos/acme/site/issues/comments/5001/reactions/101', (string)$deletes[0]->getUri());
    }

    public function testResolvesRepositoryMetadataForAThreadChannel(): void
    {
        $this->githubFake([['GET', 'https://api.github.com/repos/acme/site', $this->githubJson(['name' => 'site', 'full_name' => 'acme/site'])]]);

        $channel = $this->client->getChannel('acme/site');

        self::assertSame('site', $channel->name);
        self::assertFalse($channel->isDirectMessage);
        self::assertSame('acme/site', $channel->id);

        self::assertCount(1, collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://api.github.com/repos/acme/site')->toList());
    }

    public function testFallsBackToTheRequestedRepositoryWhenGithubAnswersWithoutOne(): void
    {
        $this->githubFake([['GET', 'https://api.github.com/repos/acme/site', $this->githubJson([])]]);

        $channel = $this->client->getChannel('acme/site');

        self::assertSame('acme/site', $channel->id);
        self::assertNull($channel->name);
    }

    public function testFindsARepositoryWithoutLookingItUpAgain(): void
    {
        $this->githubFake([['GET', 'https://api.github.com/repos/acme/site', $this->githubJson(['name' => 'site', 'full_name' => 'acme/site'])]]);

        $channel = $this->client->findChannel('#acme/site');

        self::assertSame('acme/site', $channel->id);
        self::assertSame('site', $channel->name);
        self::assertFalse($channel->isDirectMessage);
        self::assertCount(1, $this->githubRequests());
    }

    public function testReturnsNothingForARepositoryGithubCannotFind(): void
    {
        $this->githubFake([['GET', 'https://api.github.com/repos/acme/nope', $this->githubJson(['message' => 'Not Found'], 404)]]);

        self::assertNull($this->client->findChannel('acme/nope'));
    }

    public function testSurfacesRepositoryLookupFailuresThatAreNotAMissingRepository(): void
    {
        $this->githubFake([['GET', 'https://api.github.com/repos/acme/site', $this->githubJson(['message' => 'Bad credentials'], 401)]]);

        $this->expectException(GithubRequestException::class);
        $this->expectExceptionMessage('Bad credentials');

        $this->client->findChannel('acme/site');
    }

    public function testLooksAGithubUserUpByLogin(): void
    {
        $this->githubFake([['GET', 'https://api.github.com/users/acmejane', $this->githubJson(['login' => 'acmejane', 'name' => 'Acme Jane', 'type' => 'User'])]]);

        $found = $this->client->findUser('@acmejane');

        self::assertSame('acmejane', $found?->id);
        self::assertSame('Acme Jane', $found?->name);
        self::assertSame('acmejane', $this->client->getUser('acmejane')?->username);

        self::assertCount(2, collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://api.github.com/users/acmejane')->toList());
    }

    public function testReturnsNothingForALoginGithubCannotFind(): void
    {
        $this->githubFake([['GET', 'https://api.github.com/users/nobody', $this->githubJson(['message' => 'Not Found'], 404)]]);

        self::assertNull($this->client->getUser('nobody'));
    }

    public function testMentionsGithubUsersByLogin(): void
    {
        self::assertSame('@acmejane', $this->client->mention('@acmejane'));
        self::assertSame('@acmejane', $this->client->mention('acmejane'));
    }

    public function testEncodesMessageIdsInCommentPaths(): void
    {
        self::assertSame(
            'repos/acme/site/issues/comments/12%2F..%2F..%2Fadmin',
            $this->client->commentPath($this->target(), 'comment:12/../../admin'),
        );
        self::assertSame(
            'repos/acme/site/pulls/comments/9%20x',
            $this->client->commentPath($this->target(), 'review_comment:9 x'),
        );
        self::assertSame(
            'repos/acme/site/issues/4%3A2',
            $this->client->commentPath($this->target(), 'issue:4:2'),
        );
    }

    public function testTalksToAGithubEnterpriseApiWhenOneIsConfigured(): void
    {
        $this->githubMock('GET', 'https://github.example.com/api/v3/repos/acme/site/installation', $this->githubJson(['id' => 678]));
        $this->githubMock('POST', 'https://github.example.com/api/v3/app/installations/678/access_tokens', $this->githubJson(['token' => 'ghs_test']));
        $this->githubMock('POST', 'https://github.example.com/api/v3/repos/acme/site/issues/42/comments', $this->githubJson(['id' => 5001]));

        $this->newClient(['baseUrl' => 'https://github.example.com/api/v3/'])->sendRaw($this->target(), 'Hello');

        self::assertCount(1, collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://github.example.com/api/v3/repos/acme/site/issues/42/comments')->toList());
    }
}
