<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Contract;

use Cake\Http\Client\Response;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Contract\RateLimit;
use Crustum\AiInteraction\Transport\Contract\RateLimited as TransportRateLimited;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Contract\TransportException;
use Crustum\AiInteraction\Transport\Contract\UserRef;
use Crustum\AiInteraction\Transport\Github\GithubException;
use Crustum\AiInteraction\Transport\Github\GithubRequestException;
use Crustum\AiInteraction\Transport\Github\RateLimitedException as GithubRateLimitedException;
use Crustum\AiInteraction\Transport\RocketChat\RocketChatException;
use Crustum\AiInteraction\Transport\RocketChat\RocketChatRateLimitedException;
use Crustum\AiInteraction\Transport\RocketChat\RocketChatRequestException;
use Crustum\AiInteraction\Transport\Slack\SlackException;
use Crustum\AiInteraction\Transport\Slack\SlackRateLimitedException;
use Crustum\AiInteraction\Transport\Telegram\TelegramException;
use Crustum\AiInteraction\Transport\Telegram\TelegramRateLimitedException;
use Crustum\AiInteraction\Transport\Telegram\TelegramRequestException;
use PHPUnit\Framework\TestCase;

/**
 * Neutral contract coverage for Phase 0.
 */
final class ContractTest extends TestCase
{
    public function testTargetDefaultsToRootScope(): void
    {
        $target = new Target('C123');

        self::assertSame('C123', $target->channelId);
        self::assertNull($target->threadId);
        self::assertFalse($target->directMessage);
    }

    public function testPanifexStyleTargetUsesNullThread(): void
    {
        $envelope = new InboundEnvelope(
            new Target('C1'),
            new UserRef('U42'),
            'fix the tests',
            'fix the tests',
        );

        self::assertNull($envelope->target->threadId);
        self::assertSame('U42', $envelope->user->id);
    }

    public function testRateLimitWaitsOutSmallDelaysOnly(): void
    {
        self::assertTrue(RateLimit::waitsOut(5));
        self::assertFalse(RateLimit::waitsOut(60));
        self::assertFalse(RateLimit::waitsOut(null));
        self::assertSame(3, RateLimit::fromHeader('3'));
        self::assertNull(RateLimit::fromHeader(''));
    }

    public function testPlatformExceptionsCarryTheTransportMarker(): void
    {
        $response = new Response(['HTTP/1.1 429 Too Many Requests']);

        self::assertInstanceOf(TransportException::class, new SlackException('nope'));
        self::assertInstanceOf(TransportException::class, new TelegramException('nope'));
        self::assertInstanceOf(TransportException::class, new TelegramRequestException('nope', $response));
        self::assertInstanceOf(TransportException::class, new GithubException('nope'));
        self::assertInstanceOf(TransportException::class, new GithubRequestException('nope', $response));
        self::assertInstanceOf(TransportException::class, new RocketChatException('nope'));
        self::assertInstanceOf(TransportException::class, new RocketChatRequestException('nope', $response));
    }

    public function testRateLimitedExceptionsExposeRetryAfter(): void
    {
        $response = new Response(['HTTP/1.1 429 Too Many Requests']);

        $exceptions = [
            new SlackRateLimitedException('slow', 12),
            new TelegramRateLimitedException('slow', $response, 34),
            new GithubRateLimitedException('slow', $response, 56),
            new RocketChatRateLimitedException('slow', $response, 78),
        ];

        foreach ($exceptions as $exception) {
            self::assertInstanceOf(TransportRateLimited::class, $exception);
            self::assertInstanceOf(TransportException::class, $exception);
        }

        self::assertSame(12, $exceptions[0]->retryAfter());
        self::assertSame(34, $exceptions[1]->retryAfter());
        self::assertSame(56, $exceptions[2]->retryAfter());
        self::assertSame(78, $exceptions[3]->retryAfter());
    }
}
