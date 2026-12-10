<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\RocketChat;

use Crustum\AiInteraction\Transport\RocketChat\RocketChatParser;
use PHPUnit\Framework\TestCase;

/**
 * Rocket.Chat inbound parser coverage.
 *
 * Ports the protocol half of Panifex `RocketChatTransportTest`: what counts
 * as a person speaking and how one `stream-room-messages` object maps to a
 * neutral envelope. Policy (allowlists, own messages, question widgets)
 * stays in Panifex and is not asserted here.
 */
final class RocketChatParserTest extends TestCase
{
    /**
     * Build one raw room message.
     *
     * @param array<string, mixed> $extra Raw fields merged over the envelope message.
     * @return array<string, mixed> Raw message object.
     */
    private function message(array $extra = []): array
    {
        return array_merge([
            '_id' => 'msg1',
            'rid' => 'room1',
            'msg' => 'fix the bug',
            'ts' => ['$date' => 1700000000000],
            'u' => ['_id' => 'u1', 'username' => 'ann', 'name' => 'Ann'],
        ], $extra);
    }

    public function testDoesNotMistakeRoomBookkeepingForPerson(): void
    {
        self::assertFalse(RocketChatParser::isFromPerson(['t' => 'uj', 'u' => ['_id' => 'u1']]));
        self::assertFalse(RocketChatParser::isFromPerson(['rid' => 'room1', 'msg' => 'hi']));
        self::assertTrue(RocketChatParser::isFromPerson(['u' => ['_id' => 'u1'], 'msg' => 'fix the bug']));
    }

    public function testParsesRoomMessageToEnvelope(): void
    {
        $envelope = new RocketChatParser()->parse($this->message());

        self::assertNotNull($envelope);
        self::assertSame('room1', $envelope->target->channelId);
        self::assertNull($envelope->target->threadId);
        self::assertSame('u1', $envelope->user->id);
        self::assertSame('ann', $envelope->user->username);
        self::assertSame('Ann', $envelope->user->name);
        self::assertSame('fix the bug', $envelope->text);
        self::assertSame('fix the bug', $envelope->raw);
        self::assertSame('msg1', $envelope->eventId);
        self::assertSame(1700000000.0, $envelope->sentAt);
        self::assertFalse($envelope->user->isSelf);
    }

    public function testMarksOwnMessagesAsSelf(): void
    {
        $envelope = new RocketChatParser()->parse($this->message(), 'u1');

        self::assertNotNull($envelope);
        self::assertTrue($envelope->user->isSelf);
    }

    public function testHandsAgentWhatPersonTypedNotWhatRocketChatSent(): void
    {
        $envelope = new RocketChatParser()->parse($this->message(['msg' => '<@bot1> change &lt;h1&gt;']));

        self::assertNotNull($envelope);
        self::assertSame('change <h1>', $envelope->text);
        self::assertSame('<@bot1> change &lt;h1&gt;', $envelope->raw);
    }

    public function testFlagsMentionWhenBotUserIdIsMentioned(): void
    {
        $envelope = new RocketChatParser()->parse($this->message(['msg' => '<@bot1> hi']), 'bot1');

        self::assertNotNull($envelope);
        self::assertTrue($envelope->isMention);

        $plain = new RocketChatParser()->parse($this->message(['msg' => 'hi']), 'bot1');

        self::assertNotNull($plain);
        self::assertFalse($plain->isMention);

        $listed = new RocketChatParser()->parse($this->message([
            'msg' => 'hi',
            'mentions' => [['_id' => 'bot1', 'username' => 'bot']],
        ]), 'bot1');

        self::assertNotNull($listed);
        self::assertTrue($listed->isMention);
    }

    public function testStripsMentionRouterStringFromText(): void
    {
        $envelope = new RocketChatParser()->parse($this->message(['msg' => '@bot help']), 'bot1');

        self::assertNotNull($envelope);
        self::assertTrue($envelope->isMention);
        self::assertSame('help', $envelope->text);
        self::assertSame('@bot help', $envelope->raw);
    }

    public function testMapsThreadReplyToThreadTarget(): void
    {
        $envelope = new RocketChatParser()->parse($this->message([
            'msg' => 'reply in thread',
            'tmid' => 'parent1',
        ]), 'bot1');

        self::assertNotNull($envelope);
        self::assertSame('room1', $envelope->target->channelId);
        self::assertSame('parent1', $envelope->target->threadId);
    }

    public function testSkipsBookkeepingMessages(): void
    {
        self::assertNull(new RocketChatParser()->parse($this->message(['t' => 'uj'])));
        self::assertNull(new RocketChatParser()->parse(['rid' => 'room1', 'msg' => 'hi']));
    }

    public function testFlagsFileMessagesAsAttachments(): void
    {
        $envelope = new RocketChatParser()->parse($this->message(['msg' => '', 'attachments' => [['id' => 'F1']]]));

        self::assertNotNull($envelope);
        self::assertCount(1, $envelope->attachments);
    }
}
