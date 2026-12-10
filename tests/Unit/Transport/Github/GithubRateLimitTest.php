<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Github;

use Cake\Http\Client\Response;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Github\GithubRequestException;
use Crustum\AiInteraction\Transport\Github\RateLimitedException;

/**
 * GitHub rate-limit coverage.
 *
 * Ports AiDialog Feature/Driver/Github/RateLimitTest. Short delays wait out
 * inline; longer ones surface as RateLimitedException with the retry delay.
 */
final class GithubRateLimitTest extends GithubTransportTestCase
{
    public function testWaitsOutAShortSecondaryRateLimitAndCommentsAgain(): void
    {
        $this->githubFake([
            ['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', new Response(
                ['HTTP/1.1 403 Forbidden', 'Content-Type: application/json', 'Retry-After: 3'],
                (string)json_encode(['message' => 'You have exceeded a secondary rate limit.']),
            )],
            ['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson(['id' => 5002], 201)],
        ]);

        $sent = $this->client->send($this->target(), OutboundMessage::text('Shipped.'));

        self::assertSame('comment:5002', $sent->id);
        self::assertCount(2, $this->githubRequests());
    }

    public function testWaitsForTheRateLimitToReset(): void
    {
        $reset = (string)(time() + 120);

        $this->githubFake([
            ['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', new Response(
                ['HTTP/1.1 403 Forbidden', 'Content-Type: application/json', 'X-RateLimit-Remaining: 0', 'X-RateLimit-Reset: ' . $reset],
                (string)json_encode(['message' => 'API rate limit exceeded.']),
            )],
        ]);

        try {
            $this->client->send($this->target(), OutboundMessage::text('Shipped.'));

            self::fail('The rate limit was not thrown.');
        } catch (RateLimitedException $rateLimitedException) {
            self::assertGreaterThanOrEqual(119, $rateLimitedException->retryAfter());
            self::assertLessThanOrEqual(120, $rateLimitedException->retryAfter());
        }
    }

    public function testWaitsAMinuteForASecondaryRateLimitWithoutARetryHeader(): void
    {
        $this->githubFake([
            ['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson(['message' => 'You have exceeded a secondary rate limit.'], 403)],
        ]);

        try {
            $this->client->send($this->target(), OutboundMessage::text('Shipped.'));

            self::fail('The rate limit was not thrown.');
        } catch (RateLimitedException $rateLimitedException) {
            self::assertSame(60, $rateLimitedException->retryAfter());
        }

        self::assertCount(1, $this->githubRequests());
    }

    public function testDoesNotAskForANewInstallationTokenWhenTheTokenRequestIsRateLimited(): void
    {
        $this->githubFake([
            ['POST', 'https://api.github.com/app/installations/678/access_tokens', new Response(
                ['HTTP/1.1 429 Too Many Requests', 'Content-Type: application/json', 'Retry-After: 30'],
                (string)json_encode(['message' => 'API rate limit exceeded.']),
            )],
        ]);

        try {
            $this->client->send($this->target(), OutboundMessage::text('Shipped.'));

            self::fail('The rate limit was not thrown.');
        } catch (RateLimitedException $rateLimitedException) {
            self::assertSame(30, $rateLimitedException->retryAfter());
        }

        self::assertCount(2, $this->history);
        self::assertTrue(str_ends_with((string)$this->history[1]->getUri(), '/access_tokens'));
    }

    public function testDoesNotMistakeAForbiddenRequestForARateLimit(): void
    {
        $this->githubFake([
            ['POST', 'https://api.github.com/repos/acme/site/issues/42/comments', $this->githubJson(['message' => 'Resource not accessible by integration'], 403)],
        ]);

        try {
            $this->client->send($this->target(), OutboundMessage::text('Shipped.'));

            self::fail('The forbidden request was not thrown.');
        } catch (GithubRequestException $githubRequestException) {
            self::assertNotInstanceOf(RateLimitedException::class, $githubRequestException);
        }
    }
}
