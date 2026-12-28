<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Slack;

use Crustum\AiInteraction\Test\Transport\TransportTestCase;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Slack\SlackWebhookParser;

/**
 * Webhook parser coverage.
 *
 * Ports the AiDialog Slack verification and normalization tests plus the
 * Panifex transport protocol cases (person-message filtering, field
 * normalization, slash routing). Policy stays out: allowlists, stale
 * drops, and question state live in the pump, not here.
 */
final class WebhookParserTest extends TransportTestCase
{
    private SlackWebhookParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = new SlackWebhookParser('UBOT', 'BSELF', 'A123');
    }

    /**
     * Signed webhook body.
     */
    private function signed(string $body, string $secret = 'secret', ?int $timestamp = null): array
    {
        $timestamp ??= time();

        return [$body, (string)$timestamp, 'v0=' . hash_hmac('sha256', "v0:{$timestamp}:{$body}", $secret)];
    }

    public function testVerifiesV0SignaturesAndRejectsStaleTimestamps(): void
    {
        $body = (string)json_encode($this->transportPayload('slack/app_mention'));
        [$body, $timestamp, $signature] = $this->signed($body);

        self::assertTrue($this->parser->verify($body, $timestamp, $signature, 'secret'));

        [, $staleTimestamp, $staleSignature] = $this->signed($body, 'secret', time() - 301);
        self::assertFalse($this->parser->verify($body, $staleTimestamp, $staleSignature, 'secret'));

        [, $timestamp, $signature] = $this->signed($body, 'wrong-secret');
        self::assertFalse($this->parser->verify($body, $timestamp, $signature, 'secret'));
    }

    public function testRejectsRequestsMissingTheirSignatureHeaders(): void
    {
        $body = (string)json_encode($this->transportPayload('slack/app_mention'));
        [$body, $timestamp, $signature] = $this->signed($body);

        self::assertFalse($this->parser->verify($body, '', $signature, 'secret'));
        self::assertFalse($this->parser->verify($body, $timestamp, '', 'secret'));
    }

    public function testRejectsRequestsWhenTheWebhookSecretIsNotConfigured(): void
    {
        $body = (string)json_encode($this->transportPayload('slack/app_mention'));
        [$body, $timestamp, $signature] = $this->signed($body, '');

        self::assertFalse($this->parser->verify($body, $timestamp, $signature, ''));
    }

    public function testAnswersTheUrlVerificationChallengeInline(): void
    {
        self::assertSame(
            '{"challenge":"ch4113ng3"}',
            $this->parser->createInlineResponse(['type' => 'url_verification', 'challenge' => 'ch4113ng3']),
        );
    }

    public function testIgnoresAChallengeThatOnlyAppearsOutsideTheBody(): void
    {
        self::assertNull($this->parser->createInlineResponse(['command' => '/status', 'channel_id' => 'C123']));
    }

    public function testNormalizesAnAppMentionIntoAMentionMessageThreadedOnTheMention(): void
    {
        [$envelope] = $this->parser->parse($this->transportPayload('slack/app_mention'));

        self::assertInstanceOf(InboundEnvelope::class, $envelope);
        self::assertTrue($envelope->isMention);
        self::assertSame('C123', $envelope->target->channelId);
        self::assertSame('1700000000.000100', $envelope->target->threadId);
        self::assertSame('Ev0001', $envelope->eventId);
        self::assertSame('1700000000.000100', $envelope->rawPayload['event_ts']);
        self::assertEqualsWithDelta(1700000000.0, $envelope->sentAt, 0.001);
        self::assertSame('help me with the deploy', $envelope->text);
        self::assertSame('<@UBOT> help me with the deploy', $envelope->raw);
    }

    public function testDistinguishesTheCurrentSlackBotFromOtherBots(): void
    {
        $payload = $this->transportPayload('slack/channel_message');
        unset($payload['event']['user']);
        $payload['event']['subtype'] = 'bot_message';
        $payload['event']['bot_id'] = 'BOTHER';

        [$external] = $this->parser->parse($payload);

        $payload['event']['bot_id'] = 'BSELF';
        $parser = new SlackWebhookParser('UBOT', 'BSELF', 'A123');
        [$self] = $parser->parse($payload);

        self::assertTrue($external->user->isBot);
        self::assertFalse($external->user->isSelf);
        self::assertTrue($self->user->isSelf);
    }

    public function testNormalizesAnImMessageIntoADirectMessage(): void
    {
        [$envelope] = $this->parser->parse($this->transportPayload('slack/direct_message'));

        self::assertTrue($envelope->isDirectMessage);
        self::assertFalse($envelope->isMention);
    }

    public function testNormalizesChannelMessageMentionsWhenAppMentionIsNotSubscribed(): void
    {
        $payload = $this->transportPayload('slack/channel_message');
        $payload['event']['text'] = '<@UBOT> deploy api';

        [$envelope] = $this->parser->parse($payload);

        self::assertTrue($envelope->isMention);
    }

    public function testDetectsMentionsFromTheSeededBotIdentityWithoutAuthorizations(): void
    {
        $payload = $this->transportPayload('slack/channel_message');
        unset($payload['authorizations']);
        $payload['event']['text'] = '<@UBOT> deploy api';

        [$envelope] = $this->parser->parse($payload);

        self::assertTrue($envelope->isMention);
    }

    public function testNormalizesPlainChannelMessages(): void
    {
        [$envelope] = $this->parser->parse($this->transportPayload('slack/channel_message'));

        self::assertSame('deploy api to production', $envelope->text);
        self::assertFalse($envelope->isMention);
        self::assertSame('1700000000.000100', $envelope->target->threadId);
    }

    public function testHandsTheAgentWhatThePersonTypedNotWhatSlackSent(): void
    {
        $payload = $this->transportPayload('slack/channel_message');
        $payload['event']['text'] = '<@UBOT> change &lt;h1&gt; on <https://example.com/x|the page>';

        [$envelope] = $this->parser->parse($payload);

        self::assertSame('change <h1> on https://example.com/x', $envelope->text);
        self::assertTrue($envelope->isMention);
    }

    public function testNormalizesBlockActionsInteractivityPayloadsIntoActions(): void
    {
        $payload = ['payload' => (string)json_encode($this->transportPayload('slack/block_actions'))];

        [$envelope] = $this->parser->parse($payload);

        self::assertSame('approve-refund', $envelope->action['actionId']);
        self::assertSame('1042', $envelope->action['value']);
        self::assertSame('1700000000.000400', $envelope->action['messageId']);
        self::assertSame('1700000001.000000', $envelope->eventId);
        self::assertSame('U123', $envelope->user->id);
        self::assertFalse($envelope->isDirectMessage);
        self::assertSame('block_actions', $envelope->rawPayload['type']);
    }

    public function testIgnoresLinkButtonClicks(): void
    {
        $fixture = $this->transportPayload('slack/block_actions');
        $fixture['actions'][] = ['type' => 'button', 'action_id' => 'link_0123456789abcdef01234567', 'action_ts' => '1700000002.000000'];

        $envelopes = $this->parser->parse(['payload' => (string)json_encode($fixture)]);

        self::assertCount(1, $envelopes);
        self::assertSame('approve-refund', $envelopes[0]->action['actionId']);
    }

    public function testResolvesInteractivityFromTheContainerWhenThePayloadHasNoMessage(): void
    {
        $payload = ['payload' => (string)json_encode($this->transportPayload('slack/block_actions_container'))];

        [$envelope] = $this->parser->parse($payload);

        self::assertSame('deploy-strategy', $envelope->action['actionId']);
        self::assertSame('canary', $envelope->action['value']);
        self::assertSame('1700000000.000600', $envelope->action['messageId']);
        self::assertSame('C777', $envelope->target->channelId);
        self::assertSame('1700000000.000500', $envelope->target->threadId);
        self::assertSame('acmecasey', $envelope->user->username);
    }

    public function testIgnoresSlackSystemMessageSubtypes(): void
    {
        foreach (['channel_join', 'channel_topic', 'group_leave', 'message_replied', 'tombstone'] as $subtype) {
            $payload = $this->transportPayload('slack/channel_message');
            $payload['event']['subtype'] = $subtype;
            $payload['event']['text'] = '<@U123> has joined the channel';

            self::assertSame([], $this->parser->parse($payload), $subtype);
        }
    }

    public function testKeepsContentCarryingMessageSubtypes(): void
    {
        foreach (['file_share', 'thread_broadcast', 'me_message', 'bot_message'] as $subtype) {
            $payload = $this->transportPayload('slack/channel_message');
            $payload['event']['subtype'] = $subtype;

            self::assertCount(1, $this->parser->parse($payload), $subtype);
        }
    }

    public function testNormalizesAMessageUpdate(): void
    {
        [$envelope] = $this->parser->parse($this->transportPayload('slack/message_changed'));

        self::assertSame('deploy web to production', $envelope->text);
        self::assertEqualsWithDelta(1700000000.0003, $envelope->sentAt, 0.000001);
        self::assertEqualsWithDelta(1700000060.0, $envelope->editedAt, 0.001);
        self::assertSame('1700000000.000100', $envelope->target->threadId);
        self::assertSame('Ev0004', $envelope->eventId);
        self::assertSame('message_changed', $envelope->rawPayload['subtype']);
    }

    public function testNormalizesAMessageDeletion(): void
    {
        [$envelope] = $this->parser->parse($this->transportPayload('slack/message_deleted'));

        self::assertSame('', $envelope->text);
        self::assertSame('1700000000.000300', $envelope->rawPayload['deleted_ts']);
        self::assertEqualsWithDelta(1700000070.0, $envelope->sentAt, 0.001);
        self::assertSame('1700000000.000100', $envelope->target->threadId);
        self::assertSame('Ev0005', $envelope->eventId);
        self::assertFalse($envelope->isDirectMessage);
        self::assertSame('message_deleted', $envelope->rawPayload['subtype']);
    }

    public function testNormalizesATombstoneMessageChangeIntoADeletion(): void
    {
        [$envelope] = $this->parser->parse($this->transportPayload('slack/message_tombstone'));

        self::assertSame('', $envelope->text);
        self::assertSame('1700000000.000300', $envelope->rawPayload['message']['ts']);
        self::assertEqualsWithDelta(1700000080.0, $envelope->sentAt, 0.001);
        self::assertSame('C123', $envelope->target->channelId);
        self::assertSame('1700000000.000100', $envelope->target->threadId);
        self::assertSame('Ev0006', $envelope->eventId);
        self::assertFalse($envelope->isDirectMessage);
        self::assertSame('tombstone', $envelope->rawPayload['message']['subtype']);
    }

    public function testReadsTheDeletedAuthorFromThePreviousMessageWhenATombstoneCarriesOne(): void
    {
        $payload = $this->transportPayload('slack/message_tombstone');
        $payload['event']['previous_message'] = [
            'type' => 'message',
            'user' => 'U123',
            'text' => 'hello there',
            'ts' => '1700000000.000300',
            'thread_ts' => '1700000000.000100',
        ];

        [$envelope] = new SlackWebhookParser('UBOT', 'BSELF', 'A123')->parse($payload);

        self::assertSame('U123', $envelope->user->id);
        self::assertFalse($envelope->user->isSelf);
    }

    public function testMarksATombstoneForTheBotOwnMessageAsSelf(): void
    {
        $payload = $this->transportPayload('slack/message_tombstone');
        $payload['event']['previous_message'] = ['user' => 'UBOT', 'ts' => '1700000000.000300'];

        [$envelope] = new SlackWebhookParser('UBOT', 'BSELF', 'A123')->parse($payload);

        self::assertTrue($envelope->user->isSelf);
    }

    public function testThreadsATombstoneOnItselfWhenItHasNoThreadParent(): void
    {
        $payload = $this->transportPayload('slack/message_tombstone');
        unset($payload['event']['message']['thread_ts']);

        [$envelope] = $this->parser->parse($payload);

        self::assertSame('1700000000.000300', $envelope->target->threadId);
    }

    public function testTreatsATombstoneInADirectMessageAsADirectMessageDeletion(): void
    {
        $payload = $this->transportPayload('slack/message_tombstone');
        $payload['event']['channel_type'] = 'im';

        [$envelope] = $this->parser->parse($payload);

        self::assertTrue($envelope->isDirectMessage);
    }

    public function testIgnoresMalformedSlackMessageLifecycleEvents(): void
    {
        $cases = [
            'updated message without content' => function (array &$payload): void {
                unset($payload['event']['message']);
            },
            'updated message without identity' => function (array &$payload): void {
                unset($payload['event']['message']['ts']);
            },
            'deleted message without identity' => function (array &$payload): void {
                unset($payload['event']['deleted_ts'], $payload['event']['previous_message']['ts']);
            },
            'lifecycle event without channel' => function (array &$payload): void {
                unset($payload['event']['channel']);
            },
            'tombstone without identity' => function (array &$payload): void {
                unset($payload['event']['message']['ts']);
            },
            'tombstone without content' => function (array &$payload): void {
                unset($payload['event']['message']);
            },
            'tombstone without channel' => function (array &$payload): void {
                unset($payload['event']['channel']);
            },
        ];

        $fixtures = [
            'updated message without content' => 'slack/message_changed',
            'updated message without identity' => 'slack/message_changed',
            'deleted message without identity' => 'slack/message_deleted',
            'lifecycle event without channel' => 'slack/message_deleted',
            'tombstone without identity' => 'slack/message_tombstone',
            'tombstone without content' => 'slack/message_tombstone',
            'tombstone without channel' => 'slack/message_tombstone',
        ];

        foreach ($cases as $label => $break) {
            $payload = $this->transportPayload($fixtures[$label]);
            $break($payload);

            self::assertSame([], $this->parser->parse($payload), $label);
        }
    }

    public function testNormalizesSlashCommands(): void
    {
        [$envelope] = $this->parser->parse($this->transportPayload('slack/slash_command'));

        self::assertSame('status', $envelope->action['actionId']);
        self::assertSame('production', $envelope->text);
        self::assertSame('13345224609.738474920.8088930838d88f008e1', $envelope->eventId);
        self::assertFalse($envelope->isDirectMessage);
        self::assertSame('https://hooks.slack.com/commands/T123/1234/abcd', $envelope->rawPayload['response_url']);
    }

    public function testKeepsSlashCommandTextVerbatimForUnknownSubcommands(): void
    {
        $payload = $this->transportPayload('slack/slash_command');
        $payload['text'] = 'fix the failing tests';

        [$envelope] = $this->parser->parse($payload);

        self::assertSame('fix the failing tests', $envelope->text);
        self::assertSame('status', $envelope->action['actionId']);
    }

    public function testNormalizesReactions(): void
    {
        [$envelope] = $this->parser->parse([
            'type' => 'event_callback',
            'event' => [
                'type' => 'reaction_added',
                'user' => 'U123',
                'reaction' => 'thumbsup',
                'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
                'event_ts' => '1700000001.000000',
            ],
        ]);

        self::assertSame('thumbsup', $envelope->reaction['emoji']);
        self::assertSame('1700000000.000100', $envelope->reaction['messageId']);
        self::assertSame('C123', $envelope->target->channelId);
        self::assertSame('1700000000.000100', $envelope->target->threadId);
        self::assertTrue($envelope->reaction['added']);
        self::assertFalse($envelope->isDirectMessage);
        self::assertSame('1700000001.000000', $envelope->rawPayload['event_ts']);
    }

    public function testMarksAReactionAddedByTheCurrentBotAsSelf(): void
    {
        [$envelope] = $this->parser->parse([
            'type' => 'event_callback',
            'authorizations' => [['user_id' => 'USELF']],
            'event' => [
                'type' => 'reaction_added',
                'user' => 'USELF',
                'reaction' => 'eyes',
                'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
                'event_ts' => '1700000001.000000',
            ],
        ]);

        self::assertTrue($envelope->user->isSelf);
    }

    public function testDoesNotMarkAReactionAddedByAnotherMemberAsSelf(): void
    {
        [$envelope] = new SlackWebhookParser('UBOT', 'BSELF', 'A123')->parse([
            'type' => 'event_callback',
            'authorizations' => [['user_id' => 'USELF']],
            'event' => [
                'type' => 'reaction_removed',
                'user' => 'U123',
                'reaction' => 'eyes',
                'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
                'event_ts' => '1700000001.000000',
            ],
        ]);

        self::assertFalse($envelope->user->isSelf);
    }

    public function testLeavesAReactionAtTheChannelRootWhenTheItemCarriesNoTimestamp(): void
    {
        [$envelope] = $this->parser->parse([
            'type' => 'event_callback',
            'event' => [
                'type' => 'reaction_added',
                'user' => 'U123',
                'reaction' => 'thumbsup',
                'item' => ['channel' => 'C123'],
                'event_ts' => '1700000001.000000',
            ],
        ]);

        self::assertNull($envelope->target->threadId);
        self::assertNull($envelope->reaction['messageId']);
    }

    public function testNormalizesRemovedReactions(): void
    {
        [$envelope] = $this->parser->parse([
            'type' => 'event_callback',
            'event' => [
                'type' => 'reaction_removed',
                'user' => 'U123',
                'reaction' => 'thumbsup',
                'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
                'event_ts' => '1700000001.000000',
            ],
        ]);

        self::assertSame('thumbsup', $envelope->reaction['emoji']);
        self::assertFalse($envelope->reaction['added']);
    }

    public function testIgnoresASlackEventTypeItDoesNotNormalize(): void
    {
        $payload = $this->transportPayload('slack/channel_message');
        $payload['event'] = ['type' => 'team_join', 'user' => ['id' => 'U999']];

        self::assertSame([], $this->parser->parse($payload));
    }

    public function testRecognizesItsOwnAppWithoutAskingSlackWhoItIs(): void
    {
        $payload = $this->transportPayload('slack/channel_message');
        $payload['api_app_id'] = 'A123';
        $payload['authorizations'] = [];
        unset($payload['event']['user']);
        $payload['event']['subtype'] = 'bot_message';
        $payload['event']['bot_id'] = 'BOTHER';
        $payload['event']['bot_profile'] = ['app_id' => 'A123'];

        [$envelope] = new SlackWebhookParser('', '', 'A123')->parse($payload);

        self::assertTrue($envelope->user->isSelf);
        self::assertTrue($envelope->user->isBot);
    }

    public function testReportsAnUnknownBotAsSomeoneElseWithoutCallingSlack(): void
    {
        $payload = $this->transportPayload('slack/channel_message');
        $payload['authorizations'] = [];
        unset($payload['event']['user']);
        $payload['event']['subtype'] = 'bot_message';
        $payload['event']['bot_id'] = 'BOTHER';

        [$envelope] = new SlackWebhookParser()->parse($payload);

        self::assertFalse($envelope->user->isSelf);
    }

    public function testLeavesTheEventIdNullWhenAReactionCarriesNoEventTimestamp(): void
    {
        [$envelope] = $this->parser->parse([
            'type' => 'event_callback',
            'event' => [
                'type' => 'reaction_added',
                'user' => 'U123',
                'reaction' => 'thumbsup',
                'item' => ['channel' => 'C123', 'ts' => '1700000000.000100'],
            ],
        ]);

        self::assertNull($envelope->eventId);
    }

    public function testNormalizesSharedFilesIntoAttachments(): void
    {
        $payload = $this->transportPayload('slack/channel_message');
        $payload['event']['files'] = [[
            'id' => 'F123',
            'name' => 'quarter.pdf',
            'mimetype' => 'application/pdf',
            'size' => 2048,
            'url_private' => 'https://files.slack.com/files-pri/T1-F123/quarter.pdf',
        ]];

        [$envelope] = $this->parser->parse($payload);

        self::assertCount(1, $envelope->attachments);

        $attachment = $envelope->attachments[0];

        self::assertSame('F123', $attachment->id);
        self::assertSame('quarter.pdf', $attachment->name);
        self::assertSame('application/pdf', $attachment->mimeType);
        self::assertSame(2048, $attachment->size);
        self::assertSame('https://files.slack.com/files-pri/T1-F123/quarter.pdf', $attachment->url);
    }

    public function testSkipsFilesThatCarryNoDownloadableUrl(): void
    {
        $payload = $this->transportPayload('slack/channel_message');
        $payload['event']['files'] = [
            ['id' => 'F1', 'mimetype' => 'image/png'],
            ['id' => 'F2', 'mimetype' => 'image/png', 'mode' => 'tombstone', 'url_private' => 'https://files.slack.com/f2'],
        ];

        [$envelope] = $this->parser->parse($payload);

        self::assertSame([], $envelope->attachments);
    }

    public function testLeavesAnIdLessFileWithoutAnIdentifier(): void
    {
        $payload = $this->transportPayload('slack/channel_message');
        $payload['event']['files'] = [[
            'name' => 'a.png',
            'mimetype' => 'image/png',
            'url_private' => 'https://files.slack.com/files-pri/T1/a.png',
        ]];

        [$envelope] = $this->parser->parse($payload);

        self::assertNull($envelope->attachments[0]->id);
    }
}
