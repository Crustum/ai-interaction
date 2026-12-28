<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\RocketChat;

use Crustum\AiInteraction\Test\Transport\TransportTestCase;
use Crustum\AiInteraction\Transport\RocketChat\RocketChatWebhookParser;

/**
 * Outgoing-integration parser coverage.
 *
 * Fixtures follow the documented outgoing payload shape
 * (`token/channel_id/message_id/user_id/text`); one DDP-shaped negative
 * case guards the field mapping.
 */
final class WebhookParserTest extends TransportTestCase
{
    private function payload(): array
    {
        return [
            'token' => 'secret',
            'channel_id' => 'room1',
            'channel_name' => 'general',
            'message_id' => 'msg1',
            'timestamp' => '2026-11-20T10:00:00.000Z',
            'user_id' => 'u1',
            'user_name' => 'ann',
            'text' => 'deploy the api',
        ];
    }

    public function testVerifiesTheConfiguredToken(): void
    {
        $parser = new RocketChatWebhookParser();

        self::assertTrue($parser->verify($this->payload(), 'secret'));
        self::assertFalse($parser->verify($this->payload(), 'other'));
        self::assertFalse($parser->verify($this->payload(), ''));
        self::assertFalse($parser->verify(['text' => 'hi'], 'secret'));
    }

    public function testParsesAnOutgoingPayloadToAnEnvelope(): void
    {
        $envelope = new RocketChatWebhookParser()->parse($this->payload(), 'botid');

        self::assertNotNull($envelope);
        self::assertSame('room1', $envelope->target->channelId);
        self::assertNull($envelope->target->threadId);
        self::assertSame('u1', $envelope->user->id);
        self::assertSame('ann', $envelope->user->username);
        self::assertFalse($envelope->user->isSelf);
        self::assertSame('deploy the api', $envelope->text);
        self::assertSame('msg1', $envelope->eventId);
        self::assertNotNull($envelope->sentAt);
        self::assertSame($this->payload(), $envelope->rawPayload);
    }

    public function testMarksTheBotItself(): void
    {
        $envelope = new RocketChatWebhookParser()->parse($this->payload(), 'u1');

        self::assertNotNull($envelope);
        self::assertTrue($envelope->user->isSelf);
    }

    public function testIgnoresPayloadsWithoutASenderOrRoom(): void
    {
        $parser = new RocketChatWebhookParser();
        $payload = $this->payload();
        unset($payload['user_id']);

        self::assertNull($parser->parse($payload));

        $payload = $this->payload();
        unset($payload['channel_id']);

        self::assertNull($parser->parse($payload));
    }

    public function testIgnoresDdpShapedPayloads(): void
    {
        $parser = new RocketChatWebhookParser();

        self::assertNull($parser->parse([
            '_id' => 'msg1',
            'rid' => 'room1',
            'msg' => 'deploy the api',
            'u' => ['_id' => 'u1'],
        ]));
    }
}
