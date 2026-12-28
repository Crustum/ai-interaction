<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\TelegramPoll;

use Crustum\AiInteraction\Test\Unit\Transport\Telegram\TelegramTestCase;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;

/**
 * Telegram long-poll transport coverage.
 *
 * Ports the protocol cases from Panifex
 * Unit/Remote/Telegram/TelegramTransportTest: offset advancement from
 * `ingestUpdates` and stale-update drops from `isStale`. Policy cases
 * (`allows`, greetings, local commands, streaming, approvals, cursors) stay
 * in Panifex. The 409 conflicting-poller case lives on the client
 * ({@see \Crustum\AiInteraction\Test\Unit\Transport\Telegram\ClientTest}).
 *
 * Plus the allowed new test: a webhook update and the same update delivered
 * by `getUpdates` parse into identical envelopes.
 */
final class PollTest extends TelegramTestCase
{
    public function testAdvancesTheOffsetPastEveryUpdate(): void
    {
        $first = $this->transportPayload('telegram/message');
        $second = $this->transportPayload('telegram/command');
        $second['update_id'] = 100002;

        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/getUpdates', $this->apiOk([$first, $second]));

        $poll = $this->telegramPoll();

        $envelopes = $poll->receive(0);

        self::assertCount(2, $envelopes);
        self::assertSame(100003, $poll->offset());

        $request = $this->httpJsonBody($this->history[0]);

        self::assertSame(0, $request['offset']);
        self::assertSame(0, $request['timeout']);
        self::assertSame(['message', 'edited_message', 'channel_post', 'edited_channel_post', 'callback_query', 'message_reaction'], $request['allowed_updates']);
    }

    public function testResumesFromTheGivenOffset(): void
    {
        $update = $this->transportPayload('telegram/message');

        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/getUpdates', $this->apiOk([$update]));

        $poll = $this->telegramPoll(offset: 100001);

        $envelopes = $poll->receive(30);

        self::assertCount(1, $envelopes);
        self::assertSame(100002, $poll->offset());
        self::assertSame(30, $this->httpJsonBody($this->history[0])['timeout']);
    }

    public function testSkipsUpdatesSentBeforeTheSessionStarted(): void
    {
        $stale = $this->transportPayload('telegram/message');
        $stale['message']['date'] = 1700000000;
        $fresh = $this->transportPayload('telegram/message');
        $fresh['update_id'] = 100002;
        $fresh['message']['date'] = 1700000100;
        $fresh['message']['text'] = 'fix the bug';

        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/getUpdates', $this->apiOk([$stale, $fresh]));

        $poll = $this->telegramPoll(startedAt: 1700000050);

        $envelopes = $poll->receive(0);

        self::assertCount(1, $envelopes);
        self::assertSame('fix the bug', $envelopes[0]->text);
        self::assertSame(100003, $poll->offset());
    }

    public function testParsesCallbackQueriesIntoActionEnvelopes(): void
    {
        $update = $this->transportPayload('telegram/callback_query');

        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/getUpdates', $this->apiOk([$update]));
        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/answerCallbackQuery', $this->apiOk(true));

        $client = $this->telegramClient();
        $poll = $this->telegramPoll($client);

        $envelopes = $poll->receive(0);

        self::assertCount(1, $envelopes);
        self::assertSame('approve-refund', $envelopes[0]->action['actionId']);
        self::assertSame('1042', $envelopes[0]->action['value']);
        self::assertCount(2, $this->history);
    }

    public function testParsesReactionUpdatesIntoReactionEnvelopes(): void
    {
        $update = [
            'update_id' => 42,
            'message_reaction' => [
                'chat' => ['id' => 123, 'type' => 'private'],
                'message_id' => 7,
                'user' => ['id' => 55],
                'old_reaction' => [],
                'new_reaction' => [['type' => 'emoji', 'emoji' => '🎉']],
            ],
        ];

        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/getUpdates', $this->apiOk([$update]));

        $envelopes = $this->telegramPoll()->receive(0);

        self::assertCount(1, $envelopes);
        self::assertSame('🎉', $envelopes[0]->reaction['emoji']);
        self::assertTrue($envelopes[0]->reaction['added']);
    }

    public function testWebhookAndPollArrivalsProduceIdenticalEnvelopes(): void
    {
        $message = $this->transportPayload('telegram/message');
        $callback = $this->transportPayload('telegram/callback_query');

        $parser = $this->telegramParser();

        $webhookEnvelopes = [...$parser->events($message), ...$parser->events($callback)];

        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/getUpdates', $this->apiOk([$message, $callback]));

        $pollEnvelopes = $this->telegramPoll()->receive(0);

        self::assertCount(2, $webhookEnvelopes);
        self::assertCount(2, $pollEnvelopes);
        self::assertEquals($webhookEnvelopes[0], $pollEnvelopes[0]);
        self::assertEquals($webhookEnvelopes[1], $pollEnvelopes[1]);
        self::assertInstanceOf(InboundEnvelope::class, $pollEnvelopes[0]);
    }
}
