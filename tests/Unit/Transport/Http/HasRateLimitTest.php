<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Http;

use Crustum\AiInteraction\Test\Transport\TransportTestCase;
use RuntimeException;

/**
 * Shared rate-limit wait decision coverage.
 */
final class HasRateLimitTest extends TransportTestCase
{
    public function testWaitsOutShortDelaysOnly(): void
    {
        $client = new RateLimitHarness(5);

        self::assertTrue($client->exposedShouldWait(new RateLimitStub(5)));
        self::assertTrue($client->exposedShouldWait(new RateLimitStub(1)));
        self::assertFalse($client->exposedShouldWait(new RateLimitStub(6)));
        self::assertFalse($client->exposedShouldWait(new RuntimeException('plain')));
    }
}
