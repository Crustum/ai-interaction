<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Git;

use Crustum\AiInteraction\Test\Transport\TransportTestCase;

/**
 * Git notes client trait coverage.
 *
 * Locks shared mechanics before Cake cache migration.
 */
final class GitNotesClientTraitTest extends TransportTestCase
{
    public function testMentionTimestampUrlAndOption(): void
    {
        $client = new GitNotesClientStub(['base' => 'https://example.com/api/', 'token' => 'x']);

        self::assertSame('@janedoe', $client->mention('@janedoe'));
        self::assertSame('@janedoe', $client->mention('janedoe'));
        self::assertSame('https://example.com/api/repos/a', $client->exposedUrl('repos/a'));
        self::assertSame('x', $client->exposedOption('token'));
        self::assertSame('', $client->exposedOption('missing'));
        self::assertGreaterThan(0, $client->timestamp('2026-01-01T00:00:00+00:00'));
    }

    public function testCacheHelpersRoundTrip(): void
    {
        GitNotesClientStub::clearCache();
        $client = new GitNotesClientStub(['cacheStore' => 'ai_interaction']);

        self::assertNull($client->exposedCached('k'));
        self::assertSame('v', $client->exposedRemember('k', 60, fn(): string => 'v'));
        self::assertSame('v', $client->exposedCached('k'));

        $client->exposedPut('j', 'w', 60);
        self::assertSame('w', $client->exposedCached('j'));

        $client->exposedForget('k', 'j');
        self::assertNull($client->exposedCached('k'));
    }

    public function testCacheKeyIsStable(): void
    {
        $client = new GitNotesClientStub();

        self::assertSame($client->exposedKey('p', 'a', 'b'), $client->exposedKey('p', 'a', 'b'));
        self::assertStringStartsWith('ai_interaction:p:', $client->exposedKey('p', 'a'));
    }

    public function testDisabledCacheBypassesStorage(): void
    {
        foreach ([[], ['cacheStore' => false], ['cacheStore' => null]] as $options) {
            $client = new GitNotesClientStub($options);
            $calls = 0;

            self::assertNull($client->exposedCached('k'));
            self::assertSame('v', $client->exposedRemember('k', 60, function () use (&$calls): string {
                $calls++;

                return 'v';
            }));
            self::assertSame(1, $calls);
            self::assertNull($client->exposedCached('k'));

            $client->exposedPut('k', 'v', 60);
            self::assertNull($client->exposedCached('k'));
        }
    }
}
