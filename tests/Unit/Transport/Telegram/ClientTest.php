<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Telegram;

use Cake\Http\Client\Exception\NetworkException;
use Cake\Http\Client\Request;
use Cake\Http\Client\Response;
use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Button;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\Field;
use Crustum\AiInteraction\Card\Fields;
use Crustum\AiInteraction\Card\Text;
use Crustum\AiInteraction\Transport\Contract\AttachmentRef;
use Crustum\AiInteraction\Transport\Contract\OutboundAttachment;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Telegram\TelegramClient;
use Crustum\AiInteraction\Transport\Telegram\TelegramException;
use Crustum\AiInteraction\Transport\Telegram\TelegramRateLimitedException;
use Crustum\AiInteraction\Transport\Telegram\TelegramRequestException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Telegram client coverage.
 *
 * Ports AiDialog Feature/Driver/Telegram/SendingTest (Thread/SentMessage
 * assertions become Target/SentRef assertions), the protocol cases from
 * Feature/Driver/Telegram/ChannelTest (chat lookups; mention helpers stay in
 * AiDialog as ProvidesDeepLinks, message history stays on the AiDialog
 * Thread), the send/download cases from
 * Feature/Driver/Telegram/AttachmentTest (media normalization lives in
 * {@see \Crustum\AiInteraction\Test\Unit\Transport\Telegram\WebhookParserTest}),
 * and Feature/Driver/Telegram/RateLimitTest (flood-limit retry against the
 * shared rate-limit rule).
 */
final class ClientTest extends TelegramTestCase
{
    public function testSendsPlainStringsWithoutATelegramParseMode(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 7]));

        $sent = $this->telegramClient()->send($this->telegramTarget('12345'), OutboundMessage::text('Hello there.'));

        self::assertSame('7', $sent->id);
        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('bottest-token/sendMessage', (string)$this->history[0]->getUri());
        self::assertSame('12345', $body['chat_id']);
        self::assertSame('Hello there.', $body['text']);
        self::assertArrayNotHasKey('parse_mode', $body);
    }

    public function testDoesNotRetryUnrelatedTelegramApiErrorsAsPlainText(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiError('Too Many Requests: retry after 5', 429));

        $this->expectException(TelegramRequestException::class);

        try {
            $this->telegramClient()->send($this->telegramTarget('12345'), new OutboundMessage(card: Card::new('Busy')));
        } finally {
            self::assertCount(1, $this->history);
        }
    }

    public function testFallsBackToPlainTextWhenTelegramRejectsFormattedContent(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiError("Bad Request: can't parse entities", 400));
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 8]));

        $sent = $this->telegramClient()->sendMarkdown($this->telegramTarget('12345'), 'broken **markdown**');

        self::assertSame('8', $sent->id);
        self::assertCount(2, $this->history);

        $first = $this->httpJsonBody($this->history[0]);
        $second = $this->httpJsonBody($this->history[1]);

        self::assertSame('MarkdownV2', $first['parse_mode']);
        self::assertNotSame('broken **markdown**', $first['text']);
        self::assertSame('broken **markdown**', $second['text']);
        self::assertArrayNotHasKey('parse_mode', $second);
    }

    public function testSendsAMarkdownV2MentionLinkUnchanged(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 10]));

        $this->telegramClient()->sendMarkdown($this->telegramTarget('12345'), 'Reviewed by [Jane Doe](tg://user?id=2)');

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertSame('Reviewed by [Jane Doe](tg://user?id=2)', $body['text']);
        self::assertSame('MarkdownV2', $body['parse_mode']);
    }

    public function testRendersCardsAsInlineKeyboards(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 9]));

        $this->telegramClient()->send(
            $this->telegramTarget('12345'),
            new OutboundMessage(card: Card::new('Hi')->withChildren(Actions::new(Button::new('go')->withLabel('Go')))),
        );

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('/sendRichMessage', (string)$this->history[0]->getUri());
        self::assertArrayHasKey('reply_markup', $body);
        self::assertArrayHasKey('rich_message', $body);
    }

    public function testFallsBackToRegularTelegramCardsWhenRichMessagesAreUnavailable(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiError('Bad Request: method not found', 400));
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 9]));

        $sent = $this->telegramClient()->send(
            $this->telegramTarget('12345'),
            new OutboundMessage(card: Card::new('Hi')->withChildren(Actions::new(Button::new('go')->withLabel('Go')))),
        );

        self::assertSame('9', $sent->id);
        self::assertCount(2, $this->history);

        $fallback = $this->httpJsonBody($this->history[1]);

        self::assertStringContainsString('/sendRichMessage', (string)$this->history[0]->getUri());
        self::assertStringContainsString('/sendMessage', (string)$this->history[1]->getUri());
        self::assertSame('<b>Hi</b>', $fallback['text']);
        self::assertSame('HTML', $fallback['parse_mode']);
        self::assertArrayHasKey('reply_markup', $fallback);
    }

    public function testEditsTelegramCardsAsRichMessages(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 9]));

        $this->telegramClient()->edit($this->telegramTarget('12345'), '9', new OutboundMessage(card: Card::new('Resolved')));

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('/editMessageText', (string)$this->history[0]->getUri());
        self::assertSame('<h1>Resolved</h1>', $body['rich_message']['html']);
        self::assertSame(9, $body['message_id']);
    }

    public function testEscapesDynamicTelegramCardContent(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 10]));

        $this->telegramClient()->send(
            $this->telegramTarget('12345'),
            new OutboundMessage(card: Card::new('R&D <review>')->withChildren(Fields::new(Field::new('Owner', 'Jane & John')))),
        );

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertSame('<h1>R&amp;D &lt;review&gt;</h1><table bordered><tr><th>Owner</th><td>Jane &amp; John</td></tr></table>', $body['rich_message']['html']);
    }

    public function testFallsBackFromTelegramCardHtmlWithoutExposingTags(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiError("Bad Request: can't parse entities", 400));
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiError("Bad Request: can't parse entities", 400));
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 11]));

        $this->telegramClient()->send(
            $this->telegramTarget('12345'),
            new OutboundMessage(card: Card::new('Review')->withChildren(Text::new('**Important**'))),
        );

        self::assertCount(3, $this->history);

        $body = $this->httpJsonBody($this->history[2]);

        self::assertSame("Review\n\nImportant", $body['text']);
        self::assertArrayNotHasKey('parse_mode', $body);
    }

    public function testDoesNotLetRawTelegramCardsOverrideTransportRouting(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 12]));

        $card = Card::new('Safe')->withRaw('telegram', [
            'text' => 'Safe',
            'chat_id' => 'other',
            'message_thread_id' => 99,
        ]);

        $this->telegramClient()->send($this->telegramTarget('12345'), new OutboundMessage(card: $card));

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertSame('12345', $body['chat_id']);
        self::assertArrayNotHasKey('message_thread_id', $body);
    }

    public function testReactsWithUnicodeEmoji(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(true));

        $this->telegramClient()->addReaction($this->telegramTarget('99'), '5', '👍');

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('setMessageReaction', (string)$this->history[0]->getUri());
        self::assertSame([['type' => 'emoji', 'emoji' => '👍']], $body['reaction']);
    }

    public function testDeletesMessagesAndRemovesTelegramReactions(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(true));

        $this->telegramClient()->delete($this->telegramTarget('99'), '5');
        $this->telegramClient()->removeReaction($this->telegramTarget('99'), '5');

        self::assertCount(2, $this->history);

        $delete = $this->httpJsonBody($this->history[0]);
        $reaction = $this->httpJsonBody($this->history[1]);

        self::assertSame('99', $delete['chat_id']);
        self::assertSame(5, $delete['message_id']);
        self::assertSame([], $reaction['reaction']);
    }

    public function testTargetsTheMessageRatherThanTheChatForAnInboundMessageId(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 45]));

        $target = $this->telegramTarget('-100123');

        $this->telegramClient()->edit($target, '-100123:45', OutboundMessage::text('Edited.'));
        $this->telegramClient()->delete($target, '-100123:45');
        $this->telegramClient()->addReaction($target, '-100123:45', '👍');
        $this->telegramClient()->removeReaction($target, '-100123:45');

        self::assertCount(4, $this->history);

        foreach ($this->history as $request) {
            self::assertSame(45, $this->httpJsonBody($request)['message_id']);
        }
    }

    public function testSendsTypingActivityToTheActiveForumTopic(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(true));

        $this->telegramClient()->updateStatus($this->telegramTarget('-100123', '42'));

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('sendChatAction', (string)$this->history[0]->getUri());
        self::assertSame(42, $body['message_thread_id']);
    }

    public function testSendsNoChatActionWhenTheTypingStatusIsCleared(): void
    {
        $this->telegramClient()->updateStatus($this->telegramTarget('-100123', '42'), 'idle');

        self::assertCount(0, $this->history);
    }

    public function testNeverRepeatsTheBotTokenWhenTheTransportFails(): void
    {
        $this->httpMockBody('POST', 'https://api.telegram.org/*', $this->apiOk(true), function (): never {
            throw new NetworkException(
                'cURL error 28: Operation timed out for https://api.telegram.org/bottest-token/sendMessage',
                new Request('https://api.telegram.org/bottest-token/sendMessage', 'POST'),
            );
        });

        try {
            $this->telegramClient()->send($this->telegramTarget('999'), OutboundMessage::text('hi'));
        } catch (Throwable $throwable) {
            self::assertStringNotContainsString('test-token', $throwable->getMessage());
            self::assertStringContainsString('[redacted]', $throwable->getMessage());
            self::assertNull($throwable->getPrevious());

            return;
        }

        self::fail('The send should have failed.');
    }

    public function testEditsPlainTextInPlace(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 9]));

        $this->telegramClient()->edit($this->telegramTarget('12345'), '9', OutboundMessage::text('Resolved.'));

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('/editMessageText', (string)$this->history[0]->getUri());
        self::assertSame('Resolved.', $body['text']);
        self::assertSame(9, $body['message_id']);
        self::assertArrayNotHasKey('rich_message', $body);
    }

    public function testSurfacesAnEditTelegramRefusedForItsOwnReasons(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiError('Bad Request: message to edit not found', 400));

        $this->expectExceptionMessage('message to edit not found');

        $this->telegramClient()->edit($this->telegramTarget('12345'), '9', new OutboundMessage(card: Card::new('Resolved')));
    }

    public function testSurfacesASendTelegramRefusedForAReasonOtherThanMarkdown(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiError('Bad Request: chat not found', 400));

        $this->expectExceptionMessage('chat not found');

        $this->telegramClient()->sendMarkdown($this->telegramTarget('12345'), '**Ship it**');
    }

    public function testEditsATelegramCardAsPlainTextWhenRichMessagesAreUnsupported(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiError('Bad Request: method not found', 400));
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 9]));

        $this->telegramClient()->edit($this->telegramTarget('12345'), '9', new OutboundMessage(card: Card::new('Resolved')));

        self::assertCount(2, $this->history);

        $body = $this->httpJsonBody($this->history[1]);

        self::assertStringContainsString('/editMessageText', (string)$this->history[1]->getUri());
        self::assertSame('<b>Resolved</b>', $body['text']);
        self::assertSame('HTML', $body['parse_mode']);
    }

    public function testFetchesChatInformationAndCountsMembersOutsidePrivateChats(): void
    {
        $this->httpMockBody(
            'POST',
            'https://api.telegram.org/bottest-token/getChat',
            $this->apiOk(['id' => -100, 'type' => 'supergroup', 'title' => 'Support']),
            fn(RequestInterface $request): bool => $this->httpJsonBody($request)['chat_id'] === '-100',
        );
        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/getChatMemberCount', $this->apiOk(25));
        $this->httpMockBody(
            'POST',
            'https://api.telegram.org/bottest-token/getChat',
            $this->apiOk(['id' => 12345, 'type' => 'private', 'first_name' => 'Jane']),
            fn(RequestInterface $request): bool => $this->httpJsonBody($request)['chat_id'] === '12345',
        );

        $client = $this->telegramClient();

        $group = $client->getChat('-100');
        $memberCount = $client->getChatMemberCount('-100');
        $private = $client->getChat('12345');

        self::assertSame(-100, $group['id']);
        self::assertSame('Support', $group['title']);
        self::assertSame(25, $memberCount);
        self::assertSame('Jane', $private['first_name']);
        self::assertSame('private', $private['type']);

        self::assertCount(3, $this->history);
    }

    public function testFindsAPublicChatByUsername(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/getChat', $this->apiOk(['id' => -1001234567890, 'type' => 'channel']));

        $chat = $this->telegramClient()->findChat('@acmenews');

        self::assertSame(-1001234567890, $chat['id']);

        self::assertCount(1, $this->history);
        self::assertSame('@acmenews', $this->httpJsonBody($this->history[0])['chat_id']);
    }

    public function testReturnsNothingWhenTelegramCannotResolveTheUsername(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/getChat', $this->apiError('chat not found', 400));

        self::assertNull($this->telegramClient()->findChat('@nobody'));
    }

    public function testSurfacesAChatLookupThatFailedForAnyOtherReason(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/getChat', $this->apiError('Unauthorized', 401));

        $this->expectException(TelegramRequestException::class);

        $this->telegramClient()->findChat('@acmenews');
    }

    public function testDownloadsAFileThroughTheFileEndpoint(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/botsecret-bot-token/getFile', $this->apiOk(['file_path' => 'photos/file 1.jpg']));
        $this->httpMock(
            'GET',
            'https://api.telegram.org/file/botsecret-bot-token/*',
            new Response(['HTTP/1.1 200 OK'], 'JPEGDATA'),
        );

        $contents = new TelegramClient('secret-bot-token')->downloadAttachment(new AttachmentRef(id: 'ABC'), 1024, 10);

        self::assertSame('JPEGDATA', $contents);

        $fileRequest = null;

        foreach ($this->history as $request) {
            if (str_contains((string)$request->getUri(), '/file/bot')) {
                $fileRequest = $request;
            }
        }

        self::assertNotNull($fileRequest);
        self::assertStringContainsString('photos/file%201.jpg', (string)$fileRequest->getUri());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function traversingPaths(): array
    {
        return [
            'parent traversal' => ['../../../../etc/passwd'],
            'absolute path' => ['/etc/passwd'],
            'nested traversal' => ['photos/../../secrets.env'],
            'empty path' => [''],
        ];
    }

    #[DataProvider('traversingPaths')]
    public function testRejectsATraversingFilePath(string $path): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/botsecret-bot-token/getFile', $this->apiOk(['file_path' => $path]));

        $this->expectExceptionMessage('unusable path');

        new TelegramClient('secret-bot-token')->downloadAttachment(new AttachmentRef(id: 'ABC'), 1024, 10);
    }

    public function testNeverLeaksTheBotTokenWhenADownloadFails(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/botsecret-bot-token/getFile', $this->apiError('Internal Server Error', 500));

        try {
            new TelegramClient('secret-bot-token')->downloadAttachment(new AttachmentRef(id: 'ABC'), 1024, 10);
        } catch (Throwable $throwable) {
            self::assertSame('Unable to download the Telegram attachment [ABC].', $throwable->getMessage());
            self::assertStringNotContainsString('secret-bot-token', $throwable->getMessage());

            return;
        }

        self::fail('The download should have failed.');
    }

    public function testSendsAStoredFileAsMultipartWithACaption(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 42]));

        $sent = $this->telegramClient()->sendAttachment(
            $this->telegramTarget('999'),
            new OutboundAttachment('report.pdf', 'application/pdf', '%PDF-1.4'),
            'Latest numbers',
        );

        self::assertSame('42', $sent->id);
        self::assertCount(1, $this->history);

        $request = $this->history[0];
        $body = (string)$request->getBody();

        self::assertStringContainsString('/sendDocument', (string)$request->getUri());
        self::assertStringContainsString('multipart/form-data', $request->getHeaderLine('Content-Type'));
        self::assertStringContainsString('name="caption"', $body);
        self::assertStringContainsString('Latest numbers', $body);
        self::assertStringContainsString('filename="report.pdf"', $body);
    }

    public function testHandsARemoteUrlStraightToTelegram(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 7]));

        $this->telegramClient()->sendAttachment(
            $this->telegramTarget('999'),
            new OutboundAttachment('a.png', 'image/png', url: 'https://example.com/a.png'),
        );

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('/sendPhoto', (string)$this->history[0]->getUri());
        self::assertSame('https://example.com/a.png', $body['photo']);
    }

    public function testSurfacesARejectedUploadWithoutLeakingTheBotToken(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiError('Bad Request: file is too big', 400));

        try {
            $this->telegramClient()->sendAttachment(
                $this->telegramTarget('999'),
                new OutboundAttachment('report.pdf', 'application/pdf', '%PDF-1.4'),
            );
        } catch (TelegramRequestException $telegramRequestException) {
            self::assertStringContainsString('sendDocument', $telegramRequestException->getMessage());
            self::assertStringContainsString('file is too big', $telegramRequestException->getMessage());
            self::assertStringNotContainsString('test-token', $telegramRequestException->getMessage());

            return;
        }

        self::fail('The upload should have been rejected.');
    }

    public function testRedactsTheBotTokenFromAFailedUploadConnection(): void
    {
        $this->httpMockBody('POST', 'https://api.telegram.org/*', $this->apiOk(true), function (): never {
            throw new NetworkException(
                'cURL error 28: Operation timed out for https://api.telegram.org/bottest-token/sendDocument',
                new Request('https://api.telegram.org/bottest-token/sendDocument', 'POST'),
            );
        });

        try {
            $this->telegramClient()->sendAttachment(
                $this->telegramTarget('999'),
                new OutboundAttachment('report.pdf', 'application/pdf', '%PDF-1.4'),
            );
        } catch (TelegramException $telegramException) {
            self::assertStringContainsString('[redacted]', $telegramException->getMessage());
            self::assertStringNotContainsString('test-token', $telegramException->getMessage());

            return;
        }

        self::fail('The upload should have failed.');
    }

    public function testWaitsOutAShortFloodLimitAndSendsAgain(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiError('Too Many Requests: retry after 2', 429, ['error_code' => 429, 'parameters' => ['retry_after' => 2]]));
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiOk(['message_id' => 7]));

        $sent = $this->telegramClient()->send($this->telegramTarget('12345'), OutboundMessage::text('Hello'));

        self::assertSame('7', $sent->id);
        self::assertCount(2, $this->history);
    }

    public function testThrowsTheWaitOfAFloodLimitTooLongToWaitOut(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiError('Too Many Requests: retry after 30', 429, ['error_code' => 429, 'parameters' => ['retry_after' => 30]]));

        try {
            $this->telegramClient()->send($this->telegramTarget('12345'), OutboundMessage::text('Hello'));

            self::fail('The flood limit was not thrown.');
        } catch (TelegramRateLimitedException $telegramRateLimitedException) {
            self::assertSame(30, $telegramRateLimitedException->retryAfter());
            self::assertSame(
                'Telegram API call [sendMessage] failed with status [429] and error [Too Many Requests: retry after 30].',
                $telegramRateLimitedException->getMessage(),
            );
        }

        self::assertCount(1, $this->history);
    }

    public function testThrowsAConflictWhenAnotherProcessIsPolling(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/*', $this->apiError('Conflict: terminated by other getUpdates request', 409, ['error_code' => 409]));

        $this->expectExceptionMessage('Another process is already polling this bot');

        $this->telegramClient()->getUpdates(0, 0);
    }

    public function testGetMeReturnsTheBotRecord(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/getMe', $this->apiOk(['id' => 123, 'username' => 'support_bot']));

        $me = $this->telegramClient()->getMe();

        self::assertSame('support_bot', $me['username']);
        self::assertCount(1, $this->history);
        self::assertStringContainsString('/getMe', (string)$this->history[0]->getUri());
    }

    public function testGetWebhookInfoReturnsTheWebhookUrl(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/getWebhookInfo', $this->apiOk(['url' => 'https://bots.example.com/hook', 'has_custom_certificate' => false]));

        $info = $this->telegramClient()->getWebhookInfo();

        self::assertSame('https://bots.example.com/hook', $info['url']);
        self::assertCount(1, $this->history);
        self::assertStringContainsString('/getWebhookInfo', (string)$this->history[0]->getUri());
    }

    public function testDeleteWebhookCallsTheDeleteWebhookEndpoint(): void
    {
        $this->httpMock('POST', 'https://api.telegram.org/bottest-token/deleteWebhook', $this->apiOk(true));

        self::assertTrue($this->telegramClient()->deleteWebhook());
        self::assertCount(1, $this->history);
        self::assertStringContainsString('/deleteWebhook', (string)$this->history[0]->getUri());
        self::assertTrue($this->httpJsonBody($this->history[0])['drop_pending_updates']);
    }
}
