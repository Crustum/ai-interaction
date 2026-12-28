<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\GitLab;

use Crustum\AiInteraction\Transport\Contract\RateLimit;
use Crustum\AiInteraction\Transport\GitLab\RateLimitedException;

/**
 * GitLab rate-limit coverage.
 */
final class GitLabRateLimitTest extends GitLabTransportTestCase
{
    public function testWaitsInlineOnARetryAfterThenRetriesOnce(): void
    {
        $this->GitLabFake([
            ['POST', 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes', $this->GitLabJson(['message' => 'Rate limited'], 429)->withHeader('Retry-After', '0')],
            ['POST', 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes', $this->GitLabJson(['id' => 5002])],
        ]);

        $sent = $this->client->sendRaw($this->target(), 'Hello');

        self::assertSame('note:5002', $sent->id);
        self::assertCount(2, $this->GitLabRequests());
    }

    public function testSurfacesLongWaitsAsARateLimitedException(): void
    {
        $this->GitLabFake([
            ['POST', 'https://gitlab.example.com/api/v4/projects/acme%2Fsite/issues/42/notes', $this->GitLabJson(['message' => 'Rate limited'], 429)->withHeader('Retry-After', (string)(RateLimit::INLINE_MAX + 1))],
        ]);

        try {
            $this->client->sendRaw($this->target(), 'Hello');

            self::fail('Expected a rate limited exception.');
        } catch (RateLimitedException $rateLimitedException) {
            self::assertSame(RateLimit::INLINE_MAX + 1, $rateLimitedException->retryAfter());
        }
    }
}
