<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Github;

use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Github\GithubException;
use Crustum\AiInteraction\Transport\Github\GithubRequestException;
use Crustum\AiInteraction\Transport\Github\GithubWebhookParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/**
 * GitHub App authentication coverage.
 *
 * Ports AiDialog Feature/Driver/Github/InstallationTokenTest,
 * AppAuthenticationTest, and InstallationTest. Setup wizards stay in AiDialog;
 * only the JWT, installation cache, and per-account token behavior moves.
 */
final class GithubAuthTest extends GithubTransportTestCase
{
    public function testReturnsTheInstallationTokenOfARepositoryUnscopedAndReusesIt(): void
    {
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 678]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson(['token' => 'ghs_installation']));

        $client = $this->newClient();

        self::assertSame('ghs_installation', $client->installationToken('acme/site', scoped: false));
        self::assertSame('ghs_installation', $client->installationToken('acme/site', scoped: false));
        self::assertCount(2, $this->history);
        self::assertSame([[]], $this->tokenMints());
    }

    public function testSharesTheInstallationTokenWithTheCallsTheClientMakes(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 678]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson(['token' => 'ghs_installation']));
        $this->githubMock('POST', 'https://api.github.com/repos/*', $this->githubJson(['id' => 5002]));

        $client = $this->newClient();

        $client->sendRaw($this->target(), 'Hello');

        self::assertSame('ghs_installation', $client->installationToken('acme/site', scoped: false));
        self::assertCount(1, $this->tokenMints());
    }

    public function testScopesATokenToTheRepositoryByDefaultAndCachesItApartFromTheInstallationToken(): void
    {
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 678]));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/docs/installation', $this->githubJson(['id' => 678]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson(['token' => 'ghs_site']));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson(['token' => 'ghs_docs']));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson(['token' => 'ghs_installation']));

        $client = $this->newClient();

        self::assertSame('ghs_site', $client->installationToken('acme/site'));
        self::assertSame('ghs_site', $client->installationToken('acme/site', scoped: true));
        self::assertSame('ghs_docs', $client->installationToken('acme/docs'));
        self::assertSame('ghs_installation', $client->installationToken('acme/site', scoped: false));
        self::assertSame([
            ['repositories' => ['site']],
            ['repositories' => ['docs']],
            [],
        ], $this->tokenMints());
    }

    public function testFindsTheInstallationAgainWhenAScopedTokenIsRefused(): void
    {
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 678]));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 901]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson([], 404));
        $this->githubMock('POST', 'https://api.github.com/app/installations/901/access_tokens', $this->githubJson(['token' => 'ghs_reinstalled']));

        self::assertSame('ghs_reinstalled', $this->newClient()->installationToken('acme/site'));
        self::assertSame([
            ['repositories' => ['site']],
            ['repositories' => ['site']],
        ], $this->tokenMints());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidRepositories(): array
    {
        return [
            'bare name' => ['site'],
            'issue path' => ['acme/site/issues'],
            'leading slash' => ['/site'],
            'missing name' => ['acme/'],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalidRepositories')]
    public function testRejectsARepositoryThatIsNotAnOwnerAndAName(string $repository): void
    {
        $this->expectException(GithubException::class);
        $this->expectExceptionMessage("Invalid GitHub repository [{$repository}].");

        try {
            $this->newClient()->installationToken($repository);
        } finally {
            self::assertSame([], $this->history);
        }
    }

    public function testKeepsAScopedTokenAwayFromTheCallsTheClientMakes(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 678]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson(['token' => 'ghs_site']));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson(['token' => 'ghs_installation']));
        $this->githubMock('POST', 'https://api.github.com/repos/*', $this->githubJson(['id' => 5002]));

        $client = $this->newClient();

        $client->installationToken('acme/site');
        $client->sendRaw($this->target(), 'Hello');

        self::assertCount(1, collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://api.github.com/repos/acme/site/issues/42/comments'
            && $request->getHeaderLine('Authorization') === 'Bearer ghs_installation')->toList());
    }

    public function testMintsAnInstallationTokenWithASignedAppTokenAndReusesIt(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 678]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson(['token' => 'ghs_installation']));
        $this->githubMock('POST', 'https://api.github.com/repos/*', $this->githubJson(['id' => 5002]));

        $client = $this->newClient(['privateKey' => str_replace("\n", '\n', self::testPrivateKey())]);
        $target = $this->target();

        $client->sendRaw($target, 'First');
        $client->sendRaw($target, 'Second');

        $claims = $this->jwtClaims($this->history[0]);

        self::assertCount(4, $this->history);
        self::assertSame('12345', $claims['iss']);
        self::assertSame(600, $claims['exp'] - $claims['iat']);
        self::assertNotNull($this->jwtClaims($this->history[1]));
        self::assertSame('Bearer ghs_installation', $this->history[2]->getHeaderLine('Authorization'));
        self::assertSame('Bearer ghs_installation', $this->history[3]->getHeaderLine('Authorization'));
    }

    public function testFindsTheInstallationOfEachRepositoryWhenNoneIsConfigured(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 678]));
        $this->githubMock('GET', 'https://api.github.com/app/installations?per_page=1', $this->githubJson([['id' => 901]]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson(['token' => 'ghs_acme']));
        $this->githubMock('POST', 'https://api.github.com/app/installations/901/access_tokens', $this->githubJson(['token' => 'ghs_any']));
        $this->githubMock('POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson(['id' => 5002]));
        $this->githubMock('GET', 'https://api.github.com/users/acmejane', $this->githubJson(['login' => 'acmejane']));

        $client = $this->newClient();

        $client->sendRaw($this->target(), 'Hello');
        $client->getUser('acmejane');

        self::assertCount(1, collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://api.github.com/repos/acme/site/issues/42/comments'
            && $request->getHeaderLine('Authorization') === 'Bearer ghs_acme')->toList());
        self::assertCount(1, collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://api.github.com/users/acmejane'
            && $request->getHeaderLine('Authorization') === 'Bearer ghs_any')->toList());
    }

    public function testRemembersTheInstallationAWebhookDeliveryNames(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson(['token' => 'ghs_acme']));
        $this->githubMock('POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson(['id' => 5002]));

        $client = $this->newClient();

        $this->parser = new GithubWebhookParser($client);
        $this->parser->parse([...$this->transportPayload('github/issue_comment'), 'installation' => ['id' => 678]]);

        $client->sendRaw($this->target(), 'Hello');

        self::assertCount(0, collection($this->history)->filter(fn(RequestInterface $request): bool => str_ends_with((string)$request->getUri(), '/installation'))->toList());
        self::assertGreaterThan(0, collection($this->history)->filter(fn(RequestInterface $request): bool => $request->getHeaderLine('Authorization') === 'Bearer ghs_acme')->count());
    }

    public function testRefusesToSignWithAnInvalidPrivateKey(): void
    {
        $this->expectException(GithubException::class);
        $this->expectExceptionMessage('Unable to sign the GitHub App token.');

        $this->newClient(['privateKey' => 'nope'])->sendRaw($this->target(), 'Hello');
    }

    public function testRefusesToWorkForAnAppThatIsNotInstalled(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/app/installations?per_page=1', $this->githubJson([]));

        $this->expectException(GithubException::class);
        $this->expectExceptionMessage('The GitHub App is not installed on any account.');

        $this->newClient()->getUser('acmejane');
    }

    public function testRefusesAnInstallationThatIssuesNoAccessToken(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/app/installations?per_page=1', $this->githubJson([['id' => 678]]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson([]));

        $this->expectException(GithubException::class);
        $this->expectExceptionMessage('GitHub did not issue an access token for the installation [678].');

        $this->newClient()->getUser('acmejane');
    }

    public function testReadsThePrivateKeyFromAFile(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/app/installations?per_page=1', $this->githubJson([['id' => 678]]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/678/access_tokens', $this->githubJson(['token' => 'ghs_installation']));
        $this->githubMock('GET', 'https://api.github.com/users/*', $this->githubJson(['login' => 'acmejane']));

        $path = (string)tempnam(sys_get_temp_dir(), 'github-app');
        file_put_contents($path, self::testPrivateKey());

        $this->newClient(['privateKey' => 'file://' . $path])->getUser('acmejane');

        unlink($path);

        self::assertNotNull($this->jwtClaims($this->history[0]));
    }

    public function testKeepsEveryAccountOnItsOwnInstallationWhenRepositoriesShareAName(): void
    {
        $this->installationFakes();

        $client = $this->newClient();

        $client->sendRaw($this->target('acme/site', '1'), 'Hello');
        $client->sendRaw($this->target('beta/site', '1'), 'Hello');
        $client->sendRaw($this->target('acme/site', '2'), 'Hello again');

        $commented = fn(string $url, string $token): int => collection($this->history)->filter(
            fn(RequestInterface $request): bool => (string)$request->getUri() === $url
                && $request->getHeaderLine('Authorization') === "Bearer {$token}",
        )->count();

        self::assertSame(1, $commented('https://api.github.com/repos/acme/site/issues/1/comments', 'ghs_acme'));
        self::assertSame(1, $commented('https://api.github.com/repos/beta/site/issues/1/comments', 'ghs_beta'));
        self::assertSame(1, $commented('https://api.github.com/repos/acme/site/issues/2/comments', 'ghs_acme'));
        self::assertSame(2, $this->installationMints());
    }

    public function testTakesEachRepositoryInstallationFromTheDeliveryThatNamesIt(): void
    {
        $this->installationFakes();

        $this->parser->parse($this->installationDelivery('acme/site', 111));
        $this->parser->parse($this->installationDelivery('beta/site', 222));

        $this->client->sendRaw($this->target('beta/site'), 'Hello');
        $this->client->sendRaw($this->target('acme/site'), 'Hello');

        self::assertCount(0, collection($this->history)->filter(fn(RequestInterface $request): bool => str_ends_with((string)$request->getUri(), '/installation'))->toList());
        self::assertGreaterThan(0, collection($this->history)->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), '/repos/beta/site/') && $request->getHeaderLine('Authorization') === 'Bearer ghs_beta')->count());
        self::assertGreaterThan(0, collection($this->history)->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), '/repos/acme/site/') && $request->getHeaderLine('Authorization') === 'Bearer ghs_acme')->count());
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function accountRepositories(): array
    {
        return [
            'personal public' => ['acmejane', 'User', false],
            'personal private' => ['acmejane', 'User', true],
            'organization public' => ['acme', 'Organization', false],
            'organization private' => ['acme', 'Organization', true],
        ];
    }

    #[DataProvider('accountRepositories')]
    public function testNormalizesACommentTheSameForPersonalAndOrganizationRepositories(string $owner, string $type, bool $private): void
    {
        $this->installationFakes();

        $repository = ['full_name' => "{$owner}/site", 'private' => $private, 'owner' => ['login' => $owner, 'type' => $type]];

        [$envelope] = $this->parser->parse($this->installationDelivery("{$owner}/site", 1, ['repository' => $repository]));

        self::assertSame("{$owner}/site", $envelope->target->channelId);
        self::assertSame('42', $envelope->target->threadId);
        self::assertSame("created:{$owner}/site:comment:5001", $envelope->eventId);
        self::assertFalse($envelope->user->isSelf);
    }

    public function testTreatsTheAppAsItselfInEveryAccountItIsInstalledOn(): void
    {
        $this->installationFakes();

        $comment = [...$this->transportPayload('github/issue_comment')['comment'], 'user' => ['login' => 'demobot[bot]', 'type' => 'Bot']];

        [$acme] = $this->parser->parse($this->installationDelivery('acme/site', 111, ['comment' => $comment]));
        [$beta] = $this->parser->parse($this->installationDelivery('beta/site', 222, ['comment' => $comment]));

        self::assertTrue($acme->user->isSelf);
        self::assertTrue($beta->user->isSelf);
    }

    public function testAnswersAForkPullRequestOnTheRepositoryItTargets(): void
    {
        $this->installationFakes();

        $payload = $this->installationDelivery('acme/site', 111, ['action' => 'opened']);
        unset($payload['issue'], $payload['comment']);
        $payload['pull_request'] = [
            'number' => 17,
            'body' => 'Fixes a typo. @demobot please review.',
            'user' => ['login' => 'acmebob', 'type' => 'User'],
            'created_at' => '2026-01-02T09:00:00Z',
            'updated_at' => '2026-01-02T09:00:00Z',
            'base' => ['repo' => ['full_name' => 'acme/site']],
            'head' => ['repo' => ['full_name' => 'acmebob/site', 'fork' => true]],
        ];

        [$envelope] = $this->parser->parse($payload);

        $this->client->sendRaw($this->target($envelope->target->channelId, $envelope->target->threadId), 'Looks good.');

        self::assertSame('acme/site', $envelope->target->channelId);
        self::assertSame('acmebob', $envelope->user->id);
        self::assertTrue($envelope->isMention);

        self::assertCount(1, collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://api.github.com/repos/acme/site/issues/17/comments'
            && $request->getHeaderLine('Authorization') === 'Bearer ghs_acme')->toList());
        self::assertCount(0, collection($this->history)->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), 'acmebob'))->toList());
    }

    public function testRepliesToAForkPullRequestReviewCommentThroughTheTargetRepository(): void
    {
        $this->installationFakes();

        $payload = [...$this->transportPayload('github/review_comment'), 'repository' => ['full_name' => 'acme/site'], 'installation' => ['id' => 111]];

        [$envelope] = $this->parser->parse($payload);

        $this->client->sendRaw($this->target($envelope->target->channelId, $envelope->target->threadId), 'Fixed.');

        self::assertCount(1, collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://api.github.com/repos/acme/site/pulls/17/comments/7001/replies'
            && $request->getHeaderLine('Authorization') === 'Bearer ghs_acme')->toList());
    }

    public function testStartsServingARepositoryAsSoonAsTheInstallationGainsAccessToIt(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['message' => 'Not Found'], 404));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 111]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/111/access_tokens', $this->githubJson(['token' => 'ghs_acme']));
        $this->githubMock('POST', 'https://api.github.com/repos/acme/site/issues/1/comments', $this->githubJson(['id' => 9001]));

        $target = $this->target('acme/site', '1');

        try {
            $this->client->sendRaw($target, 'Hello');

            self::fail('The missing installation was not thrown.');
        } catch (GithubRequestException $githubRequestException) {
            self::assertStringContainsString('Not Found', $githubRequestException->getMessage());
        }

        self::assertSame('comment:9001', $this->client->sendRaw($target, 'Hello')->id);
    }

    public function testTreatsARepositoryOutsideTheInstallationAsNotFound(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/secret/installation', $this->githubJson(['message' => 'Not Found'], 404));

        self::assertNull($this->client->findChannel('acme/secret'));
    }

    public function testLooksUsersUpThroughTheInstallationThatLastDeliveredAWebhook(): void
    {
        $this->installationFakes();
        $this->githubMock('GET', 'https://api.github.com/users/*', $this->githubJson(['login' => 'acmejane']));

        $this->parser->parse($this->installationDelivery('beta/site', 222));

        $this->client->getUser('acmejane');

        self::assertCount(1, collection($this->history)->filter(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://api.github.com/users/acmejane'
            && $request->getHeaderLine('Authorization') === 'Bearer ghs_beta')->toList());
        self::assertCount(0, collection($this->history)->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), 'app/installations?per_page'))->toList());
    }

    public function testFindsTheNewInstallationAfterTheAppIsReinstalledAndItsTokenIsRevoked(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 111]));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 333]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/111/access_tokens', $this->githubJson(['token' => 'ghs_old']));
        $this->githubMock('POST', 'https://api.github.com/app/installations/333/access_tokens', $this->githubJson(['token' => 'ghs_new']));
        $this->githubMock('POST', 'https://api.github.com/repos/acme/site/issues/1/comments', $this->githubJson(['id' => 1]));
        $this->githubMock('POST', 'https://api.github.com/repos/acme/site/issues/1/comments', $this->githubJson(['message' => 'Bad credentials'], 401));
        $this->githubMock('POST', 'https://api.github.com/repos/acme/site/issues/1/comments', $this->githubJson(['id' => 2]));

        $target = $this->target('acme/site', '1');

        $this->client->sendRaw($target, 'First');

        self::assertSame('comment:2', $this->client->sendRaw($target, 'Second')->id);

        self::assertCount(1, collection($this->history)->filter(fn(RequestInterface $request): bool => str_ends_with((string)$request->getUri(), '/comments')
            && $request->getHeaderLine('Authorization') === 'Bearer ghs_new')->toList());
    }

    public function testFindsTheNewInstallationWhenTheCachedOneNoLongerIssuesTokens(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 111]));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 333]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/111/access_tokens', $this->githubJson(['message' => 'Not Found'], 404));
        $this->githubMock('POST', 'https://api.github.com/app/installations/333/access_tokens', $this->githubJson(['token' => 'ghs_new']));
        $this->githubMock('POST', 'https://api.github.com/repos/acme/site/issues/1/comments', $this->githubJson(['id' => 1]));

        self::assertSame('comment:1', $this->client->sendRaw($this->target('acme/site', '1'), 'Hello')->id);

        self::assertCount(1, collection($this->history)->filter(fn(RequestInterface $request): bool => str_ends_with((string)$request->getUri(), '/comments')
            && $request->getHeaderLine('Authorization') === 'Bearer ghs_new')->toList());
    }

    public function testGivesUpAfterOneRetryWhenTheInstallationStillRefusesToIssueTokens(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 111]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/111/access_tokens', $this->githubJson(['message' => 'Not Found'], 404));

        try {
            $this->client->sendRaw($this->target('acme/site', '1'), 'Hello');

            self::fail('The missing token was not thrown.');
        } catch (GithubRequestException $githubRequestException) {
            self::assertStringContainsString('Not Found', $githubRequestException->getMessage());
        }

        self::assertSame(2, $this->installationMints());
    }

    public function testSendsOutboundMessagesThroughTheClient(): void
    {
        $this->githubFake([['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson(['id' => 5002])]]);

        $sent = $this->client->send($this->target(), OutboundMessage::text('Hello'));

        self::assertSame('comment:5002', $sent->id);
        self::assertSame(['id' => 5002], $sent->raw);
    }
}
