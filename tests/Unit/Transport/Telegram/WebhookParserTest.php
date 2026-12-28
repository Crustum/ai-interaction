<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Telegram;

use Crustum\AiInteraction\Transport\Contract\AttachmentRef;
use Crustum\AiInteraction\Transport\Contract\InboundEnvelope;
use Crustum\AiInteraction\Transport\Telegram\TelegramWebhookParser;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Telegram webhook parser coverage.
 *
 * Ports AiDialog Feature/Driver/Telegram/VerificationTest (timing-safe
 * secret comparison over the header value instead of the Cake request),
 * Feature/Driver/Telegram/NormalizationTest (Thread/User/Message assertions
 * become Target/UserRef/InboundEnvelope assertions over the same
 * `telegram/*.json` fixtures), and the media-normalization cases from
 * Feature/Driver/Telegram/AttachmentTest.
 *
 * Command envelopes keep the full command text; adapters re-detect them
 * with `isCommand()` and split them with `parseCommand()`.
 */
final class WebhookParserTest extends TelegramTestCase
{
    public function testVerifiesTheWebhookSecretWithATimingSafeComparison(): void
    {
        $parser = $this->telegramParser();

        self::assertTrue($parser->verify('shh', 'shh'));
        self::assertFalse($parser->verify('shh', 'nope'));
        self::assertFalse($parser->verify('shh', ''));
    }

    public function testRejectsWebhooksWhenNoSecretIsConfigured(): void
    {
        $parser = $this->telegramParser();

        self::assertFalse($parser->verify('', ''));
        self::assertFalse($parser->verify('', 'shh'));
    }

    public function testNormalizesAPrivateMessageIntoADirectMessageEnvelope(): void
    {
        [$envelope] = $this->telegramParser()->events($this->transportPayload('telegram/message'));

        self::assertInstanceOf(InboundEnvelope::class, $envelope);
        self::assertSame('Hello there', $envelope->text);
        self::assertSame('Hello there', $envelope->raw);
        self::assertTrue($envelope->isDirectMessage);
        self::assertTrue($envelope->target->directMessage);
        self::assertSame('Jane Doe', $envelope->user->name);
        self::assertSame('janedoe', $envelope->user->username);
        self::assertSame('12345', $envelope->target->channelId);
        self::assertNull($envelope->target->threadId);
        self::assertSame('100001', $envelope->eventId);
        self::assertSame(1700000000.0, $envelope->sentAt);
        self::assertNull($envelope->editedAt);
        self::assertNull($envelope->action);
        self::assertNull($envelope->reaction);
    }

    public function testDetectsMessagesThatMentionTheConfiguredBotUsername(): void
    {
        $payload = $this->transportPayload('telegram/message');
        $payload['message']['text'] = 'Hello @acme_bot';

        [$envelope] = $this->telegramParser()->events($payload);

        self::assertTrue($envelope->isMention);
    }

    public function testMatchesTelegramMentionsCaseInsensitivelyWithAUsernameBoundary(): void
    {
        $parser = $this->telegramParser();

        $payload = $this->transportPayload('telegram/message');
        $payload['message']['text'] = 'Hello @ACME_BOT and @acme_bot-dev';

        [$envelope] = $parser->events($payload);

        self::assertTrue($envelope->isMention);

        $payload['message']['text'] = 'Hello @acme_bot-dev';

        [$envelope] = $parser->events($payload);

        self::assertFalse($envelope->isMention);
    }

    public function testNormalizesABotCommandIntoFullTextWithCommandDetection(): void
    {
        $payload = $this->transportPayload('telegram/command');
        $parser = $this->telegramParser();

        [$envelope] = $parser->events($payload);

        self::assertTrue($envelope->isDirectMessage);
        self::assertSame('/status@acme_bot production', $envelope->text);
        self::assertTrue($parser->isCommand($payload['message']));
        self::assertSame(['status', 'production'], TelegramWebhookParser::parseCommand('/status@acme_bot production'));
    }

    public function testNormalizesBotCommandsInMediaCaptions(): void
    {
        $payload = $this->transportPayload('telegram/message');
        unset($payload['text']);
        unset($payload['message']['text']);
        $payload['message']['caption'] = '/inspect photo';
        $payload['message']['caption_entities'] = [['type' => 'bot_command', 'offset' => 0, 'length' => 8]];

        $parser = $this->telegramParser();

        [$envelope] = $parser->events($payload);

        self::assertSame('/inspect photo', $envelope->text);
        self::assertTrue($parser->isCommand($payload['message']));
        self::assertSame(['inspect', 'photo'], TelegramWebhookParser::parseCommand('/inspect photo'));
    }

    public function testLeavesCommandsAddressedToAnotherBotAsMessages(): void
    {
        $payload = $this->transportPayload('telegram/command');
        $payload['message']['text'] = '/status@other_bot production';

        $parser = $this->telegramParser();

        [$envelope] = $parser->events($payload);

        self::assertSame('/status@other_bot production', $envelope->text);
        self::assertFalse($parser->isCommand($payload['message']));
    }

    public function testNormalizesChannelPostsWithTheirSenderChat(): void
    {
        $payload = $this->transportPayload('telegram/message');
        $payload['channel_post'] = $payload['message'];
        $payload['channel_post']['chat'] = ['id' => -100123, 'type' => 'channel', 'title' => 'News'];
        $payload['channel_post']['sender_chat'] = ['id' => -100123, 'type' => 'channel', 'title' => 'News'];
        unset($payload['message'], $payload['channel_post']['from']);

        [$envelope] = $this->telegramParser()->events($payload);

        self::assertSame('-100123', $envelope->target->channelId);
        self::assertSame('-100123', $envelope->user->id);
        self::assertSame('News', $envelope->user->name);
    }

    public function testNormalizesACallbackQueryIntoAnActionAndAnswersIt(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/answerCallbackQuery', $this->apiOk(true));

        $parser = $this->telegramParser('acme_bot', $this->telegramClient());

        [$envelope] = $parser->events($this->transportPayload('telegram/callback_query'));

        self::assertSame('approve-refund', $envelope->action['actionId']);
        self::assertSame('1042', $envelope->action['value']);
        self::assertSame('-1002001', $envelope->target->channelId);
        self::assertSame('60', $envelope->action['messageId']);
        self::assertFalse($envelope->isDirectMessage);
        self::assertSame('100003', $envelope->eventId);

        self::assertCount(1, $this->history);
        self::assertSame('4382bfdwdsb323b2d9', $this->httpJsonBody($this->history[0])['callback_query_id']);
    }

    public function testDispatchesTheCallbackActionEvenWhenTheAcknowledgementFails(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/answerCallbackQuery', $this->apiError('callback query is too old', 400));

        $parser = $this->telegramParser('acme_bot', $this->telegramClient());

        [$envelope] = $parser->events($this->transportPayload('telegram/callback_query'));

        self::assertSame('approve-refund', $envelope->action['actionId']);
    }

    public function testParsesACallbackQueryWithoutACallbackClient(): void
    {
        [$envelope] = $this->telegramParser()->events($this->transportPayload('telegram/callback_query'));

        self::assertSame('approve-refund', $envelope->action['actionId']);
        self::assertSame('1042', $envelope->action['value']);
        self::assertCount(0, $this->history);
    }

    public function testNormalizesEditedMessages(): void
    {
        $parser = $this->telegramParser();

        $parser->events($this->transportPayload('telegram/message'));

        $payload = $this->transportPayload('telegram/message');
        $payload['update_id'] = 100002;
        $payload['edited_message'] = $payload['message'];
        $payload['edited_message']['text'] = 'Hello again';
        $payload['edited_message']['edit_date'] = 1700000060;
        unset($payload['message']);

        [$edited] = $parser->events($payload);

        self::assertSame('100002', $edited->eventId);
        self::assertSame('Hello again', $edited->text);
        self::assertSame(1700000060.0, $edited->editedAt);
    }

    public function testEmitsAddedAndRemovedReactionsFromASingleUpdate(): void
    {
        $envelopes = $this->telegramParser()->events([
            'update_id' => 42,
            'message_reaction' => [
                'chat' => ['id' => 123, 'type' => 'private'],
                'message_id' => 7,
                'user' => ['id' => 55],
                'old_reaction' => [['type' => 'emoji', 'emoji' => '👍']],
                'new_reaction' => [['type' => 'emoji', 'emoji' => '🎉']],
            ],
        ]);

        self::assertCount(2, $envelopes);
        self::assertSame('🎉', $envelopes[0]->reaction['emoji']);
        self::assertTrue($envelopes[0]->reaction['added']);
        self::assertSame('7', $envelopes[0]->reaction['messageId']);
        self::assertTrue($envelopes[0]->isDirectMessage);
        self::assertNotSame($envelopes[0]->eventId, $envelopes[1]->eventId);
        self::assertSame('👍', $envelopes[1]->reaction['emoji']);
        self::assertFalse($envelopes[1]->reaction['added']);
        self::assertTrue($envelopes[1]->isDirectMessage);
    }

    public function testNormalizesCustomReactionsFromAnAnonymousActorChat(): void
    {
        [$envelope] = $this->telegramParser()->events([
            'update_id' => 43,
            'message_reaction' => [
                'chat' => ['id' => -100123, 'type' => 'supergroup'],
                'message_id' => 8,
                'actor_chat' => ['id' => -100456, 'type' => 'channel', 'title' => 'Moderators'],
                'old_reaction' => [],
                'new_reaction' => [['type' => 'custom_emoji', 'custom_emoji_id' => 'custom-1']],
            ],
        ]);

        self::assertSame('custom_emoji:custom-1', $envelope->reaction['emoji']);
        self::assertSame('-100456', $envelope->user->id);
        self::assertSame('Moderators', $envelope->user->name);
    }

    public function testNormalizesABotCommandSeparatedFromItsArgumentsByANewline(): void
    {
        $payload = $this->transportPayload('telegram/command');
        $payload['message']['text'] = "/status@acme_bot\nproduction";

        $parser = $this->telegramParser();

        [$envelope] = $parser->events($payload);

        self::assertTrue($parser->isCommand($payload['message']));
        self::assertSame(['status', 'production'], TelegramWebhookParser::parseCommand("/status@acme_bot\nproduction"));
        self::assertSame("/status@acme_bot\nproduction", $envelope->text);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function mediaKinds(): array
    {
        return [
            'photo' => [['photo' => [['file_id' => 'SMALL', 'file_size' => 10], ['file_id' => 'LARGE', 'file_size' => 900]]], 'image/jpeg'],
            'document' => [['document' => ['file_id' => 'D1', 'file_name' => 'a.pdf', 'mime_type' => 'application/pdf']], 'application/pdf'],
            'voice' => [['voice' => ['file_id' => 'V1']], 'audio/ogg'],
            'video' => [['video' => ['file_id' => 'M1', 'mime_type' => 'video/mp4']], 'video/mp4'],
            'sticker' => [['sticker' => ['file_id' => 'S1']], 'image/webp'],
        ];
    }

    #[DataProvider('mediaKinds')]
    public function testNormalizesEachMediaKindIntoAnAttachment(array $media, string $mimeType): void
    {
        $payload = $this->transportPayload('telegram/message');
        $payload['message'] = [...$payload['message'], ...$media];

        [$envelope] = $this->telegramParser()->events($payload);

        self::assertCount(1, $envelope->attachments);

        $attachment = $envelope->attachments[0];

        self::assertInstanceOf(AttachmentRef::class, $attachment);
        self::assertSame($mimeType, $attachment->mimeType);
    }

    public function testPicksTheLargestPhotoSize(): void
    {
        $payload = $this->transportPayload('telegram/message');
        $payload['message']['photo'] = [['file_id' => 'SMALL', 'file_size' => 10], ['file_id' => 'LARGE', 'file_size' => 900]];

        [$envelope] = $this->telegramParser()->events($payload);

        $attachment = $envelope->attachments[0];

        self::assertInstanceOf(AttachmentRef::class, $attachment);
        self::assertSame('LARGE', $attachment->id);
        self::assertSame(900, $attachment->size);
    }

    public function testDetectsTheBotAsSender(): void
    {
        $payload = $this->transportPayload('telegram/message');
        $payload['message']['from'] = ['id' => 999, 'is_bot' => true, 'first_name' => 'Acme', 'username' => 'acme_bot'];

        [$envelope] = $this->telegramParser()->events($payload);

        self::assertTrue($envelope->user->isBot);
        self::assertTrue($envelope->user->isSelf);
    }
}
