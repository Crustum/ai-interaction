<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Teams;

use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Teams\TeamsClient;

/**
 * Teams webhook normalization coverage.
 *
 * Ports upstream Feature/Drivers/Teams/NormalizationTest. Activities become
 * neutral envelopes: personal chats are direct, channel reply chains split
 * on `;messageid=`, card submits become action data.
 */
final class TeamsWebhookParserTest extends TeamsTransportTestCase
{
    public function testNormalizesAPersonalChatMessageIntoADirectEnvelope(): void
    {
        [$envelope] = $this->parser->parse($this->transportPayload('teams/personal_message'));

        self::assertInstanceOf(InboundEnvelope::class, $envelope);
        self::assertSame('Hello there', $envelope->text);
        self::assertSame('00000000-0000-0000-0000-00000000000a', $envelope->user->id);
        self::assertSame('Jane Doe', $envelope->user->name);
        self::assertFalse($envelope->user->isBot);
        self::assertFalse($envelope->isMention);
        self::assertTrue($envelope->isDirectMessage);
        self::assertSame('a:1personal-conversation', $envelope->target->channelId);
        self::assertNull($envelope->target->threadId);
        self::assertSame('1700000000001', $envelope->eventId);
        self::assertSame(1700000000, (int)$envelope->sentAt);
    }

    public function testKeepsFractionalSecondsInTheSentAtTimestamp(): void
    {
        $payload = $this->transportPayload('teams/personal_message');
        $payload['timestamp'] = '2023-11-14T22:13:20.123Z';

        [$envelope] = $this->parser->parse($payload);

        self::assertEqualsWithDelta(1700000000.123, $envelope->sentAt, 0.000001);
    }

    public function testSplitsAChannelReplyChainAndStripsTheBotMention(): void
    {
        [$envelope] = $this->parser->parse($this->transportPayload('teams/channel_mention'));

        self::assertTrue($envelope->isMention);
        self::assertFalse($envelope->isDirectMessage);
        self::assertSame('what is "due" for @Sam?', $envelope->text);
        self::assertSame('19:general@thread.tacv2', $envelope->target->channelId);
        self::assertSame('1699999999999', $envelope->target->threadId);
    }

    public function testDoesNotTreatAnotherUserMentionAsABotMention(): void
    {
        $payload = $this->transportPayload('teams/channel_mention');
        $payload['entities'] = [$payload['entities'][1]];

        [$envelope] = $this->parser->parse($payload);

        self::assertFalse($envelope->isMention);
    }

    public function testMarksMessagesFromTheBotItselfAndFromOtherBots(): void
    {
        $payload = $this->transportPayload('teams/personal_message');
        $payload['from'] = ['id' => '28:bot-app-id', 'name' => 'Teams'];

        [$self] = $this->parser->parse($payload);

        $payload['from'] = ['id' => '28:other-bot', 'name' => 'Other'];

        [$other] = $this->parser->parse($payload);

        self::assertTrue($self->user->isSelf);
        self::assertTrue($self->user->isBot);
        self::assertFalse($other->user->isSelf);
        self::assertTrue($other->user->isBot);
    }

    public function testNormalizesAnAdaptiveCardSubmitIntoActionData(): void
    {
        [$envelope] = $this->parser->parse($this->transportPayload('teams/card_action'));

        self::assertSame('approve-refund', $envelope->action['actionId'] ?? null);
        self::assertSame('1042', $envelope->action['value'] ?? null);
        self::assertSame('1699999999000', $envelope->action['messageId'] ?? null);
        self::assertTrue($envelope->isDirectMessage);
    }

    public function testReadsTheChosenOptionOfASubmittedSelect(): void
    {
        $payload = $this->transportPayload('teams/card_action');
        $payload['value'] = ['converse_action' => 'pick', 'converse_select' => 'pick', 'pick' => 'blue'];

        [$envelope] = $this->parser->parse($payload);

        self::assertSame('pick', $envelope->action['actionId'] ?? null);
        self::assertSame('blue', $envelope->action['value'] ?? null);
    }

    public function testIgnoresActivitiesThatAreNotMessagesAndMessagesWithoutText(): void
    {
        $update = $this->transportPayload('teams/personal_message');
        $update['type'] = 'conversationUpdate';

        $empty = $this->transportPayload('teams/personal_message');
        $empty['text'] = '';

        $orphan = $this->transportPayload('teams/personal_message');
        unset($orphan['conversation']);

        self::assertSame([], $this->parser->parse($update));
        self::assertSame([], $this->parser->parse($empty));
        self::assertSame([], $this->parser->parse($orphan));
    }

    public function testRemembersTheServiceUrlForLaterReplies(): void
    {
        $this->teamsFake();

        $this->parser->parse($this->transportPayload('teams/personal_message'));

        $client = new TeamsClient(['connection' => 'teams', 'clientId' => 'app-id', 'clientSecret' => 'secret', 'tenantId' => 'tenant-1', 'cacheStore' => 'ai_interaction']);

        self::assertStringStartsWith('https://smba.trafficmanager.net/amer/', $client->serviceUrl($this->client->target($this->transportPayload('teams/personal_message'))));
    }
}
