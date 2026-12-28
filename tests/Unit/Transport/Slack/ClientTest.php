<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Slack;

use Cake\Http\Client;
use Cake\Http\Client\Response;
use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Button;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\InvalidCardException;
use Crustum\AiInteraction\Test\Transport\TransportTestCase;
use Crustum\AiInteraction\Transport\Contract\AttachmentRef;
use Crustum\AiInteraction\Transport\Contract\OutboundAttachment;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Contract\UserRef;
use Crustum\AiInteraction\Transport\Slack\SlackAttachmentException;
use Crustum\AiInteraction\Transport\Slack\SlackAttachmentTooLargeException;
use Crustum\AiInteraction\Transport\Slack\SlackClient;
use Crustum\AiInteraction\Transport\Slack\SlackException;
use Crustum\AiInteraction\Transport\Slack\SlackRateLimitedException;

/**
 * Slack client coverage.
 *
 * Ports the AiDialog Slack sending, history, channel, user lookup,
 * ephemeral, attachment, and rate limit tests to the neutral transport.
 * Thread, bot, and policy behavior stays out: threads are plain targets,
 * approvals are plain cards, and allowlists live in the pump.
 */
final class ClientTest extends TransportTestCase
{
    private SlackClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = new SlackClient('xoxb-test');
    }

    /**
     * Failed Slack API response.
     */
    private function slackError(string $error, int $status = 200): Response
    {
        return new Response(
            ["HTTP/1.1 {$status} Response", 'Content-Type: application/json'],
            (string)json_encode(['ok' => false, 'error' => $error]),
        );
    }

    /**
     * Rate limited Slack API response.
     */
    private function slackRateLimited(string $error, int $retryAfter, int $status = 429): Response
    {
        return new Response(
            ["HTTP/1.1 {$status} Response", 'Content-Type: application/json', "Retry-After: {$retryAfter}"],
            (string)json_encode(['ok' => false, 'error' => $error]),
        );
    }

    /**
     * Bodies of requests to the given API path.
     *
     * @return array<int, array<string, mixed>>
     */
    private function bodies(string $path): array
    {
        $bodies = [];

        foreach ($this->history as $request) {
            if (str_contains((string)$request->getUri(), $path)) {
                $bodies[] = $this->httpJsonBody($request);
            }
        }

        return $bodies;
    }

    public function testPostsMessagesIntoTheThread(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700.1']));

        $sent = $this->client->send(new Target('C123', '1700.0'), OutboundMessage::text('Hello'));

        self::assertSame('1700.1', $sent->id);
        self::assertSame(['ok' => true, 'ts' => '1700.1'], $sent->raw);
        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('chat.postMessage', (string)$this->history[0]->getUri());
        self::assertSame('C123', $body['channel']);
        self::assertSame('1700.0', $body['thread_ts']);
        self::assertSame('Hello', $body['text']);
    }

    public function testOpensADirectMessageChannel(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['channel' => ['id' => 'D123']]));

        self::assertSame('D123', $this->client->openDirectMessage('U123'));
        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('conversations.open', (string)$this->history[0]->getUri());
        self::assertSame('U123', $body['users']);
    }

    public function testThrowsWhenSlackOpensADirectMessageWithoutAChannel(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['channel' => []]));

        $this->expectException(SlackException::class);
        $this->expectExceptionMessage('Unable to resolve a Slack direct message channel.');

        $this->client->openDirectMessage('U123');
    }

    public function testPostsCardsAsBlockKitWithAFallbackText(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700.2']));

        $this->client->send(
            new Target('C123'),
            OutboundMessage::card(Card::new('Hi')->withChildren(Actions::new(Button::new('go')->withLabel('Go')))),
        );

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertSame('Hi', $body['text']);
        self::assertArrayHasKey('blocks', $body);
    }

    public function testLeavesLinkPreviewsToSlack(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700.4']));

        $this->client->send(new Target('C123'), OutboundMessage::text('See https://example.com'));

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertArrayNotHasKey('unfurl_links', $body);
        self::assertArrayNotHasKey('unfurl_media', $body);
    }

    public function testReportsACardSlackRejectsAsTooLongAsAnInvalidCard(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ok' => false, 'error' => 'msg_blocks_too_long']));

        $this->expectException(InvalidCardException::class);
        $this->expectExceptionMessage('rejected the message as too long');

        $this->client->send(new Target('C123'), OutboundMessage::card(Card::new('Approval required')));
    }

    public function testDoesNotLetRawSlackCardsOverrideTransportRouting(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700.2']));

        $card = Card::new('Safe')->withRaw('slack', [
            'channel' => 'C-OTHER',
            'thread_ts' => 'other-thread',
            'blocks' => [['type' => 'divider']],
        ]);

        $this->client->send(new Target('C123', '1700.0'), OutboundMessage::card($card));
        $first = $this->httpJsonBody($this->history[0]);

        self::assertSame('C123', $first['channel']);
        self::assertSame('1700.0', $first['thread_ts']);

        $this->client->send(new Target('C123'), OutboundMessage::card($card));
        $second = $this->httpJsonBody($this->history[1]);

        self::assertSame('C123', $second['channel']);
        self::assertArrayNotHasKey('thread_ts', $second);
    }

    public function testReactsWithSlackShortcodes(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk([]));

        $this->client->addReaction(new Target('C123'), '1700.0', '🎉');

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('reactions.add', (string)$this->history[0]->getUri());
        self::assertSame('1700.0', $body['timestamp']);
        self::assertSame('tada', $body['name']);
    }

    public function testDeletesMessagesAndRemovesSlackReactions(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk([]));

        $target = new Target('C123');
        $this->client->delete($target, '1700.0');
        $this->client->removeReaction(new Target('C123'), '1700.0', '🎉');

        self::assertCount(2, $this->history);

        $delete = $this->httpJsonBody($this->history[0]);
        $remove = $this->httpJsonBody($this->history[1]);

        self::assertStringContainsString('chat.delete', (string)$this->history[0]->getUri());
        self::assertSame('C123', $delete['channel']);
        self::assertSame('1700.0', $delete['ts']);
        self::assertStringContainsString('reactions.remove', (string)$this->history[1]->getUri());
        self::assertSame('1700.0', $remove['timestamp']);
        self::assertSame('tada', $remove['name']);
    }

    public function testSetsAnAssistantStatusWhileTypingInAThread(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk([]));

        $this->client->updateStatus(new Target('C123', '1700.0'));

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('assistant.threads.setStatus', (string)$this->history[0]->getUri());
        self::assertSame('C123', $body['channel_id']);
        self::assertSame('1700.0', $body['thread_ts']);
        self::assertSame('is thinking...', $body['status']);
        self::assertArrayNotHasKey('loading_messages', $body);
    }

    public function testSendsACustomAssistantStatusAsALoadingMessage(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk([]));

        $this->client->updateStatus(new Target('C123', '1700.0'), 'Running get_weather...', true);

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('assistant.threads.setStatus', (string)$this->history[0]->getUri());
        self::assertSame('Running get_weather...', $body['status']);
        self::assertSame(['Running get_weather...'], $body['loading_messages']);
    }

    public function testClearsTheAssistantStatusWithAnEmptyStatus(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk([]));

        $this->client->updateStatus(new Target('C123', '1700.0'), '');

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('assistant.threads.setStatus', (string)$this->history[0]->getUri());
        self::assertSame('', $body['status']);
    }

    public function testDoesNotSetAnAssistantStatusWithoutAThread(): void
    {
        $this->client->updateStatus(new Target('C123'));

        self::assertSame([], $this->history);
    }

    public function testThrowsWhenSlackReportsAnApiError(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackError('channel_not_found'));

        $this->expectException(SlackException::class);
        $this->expectExceptionMessage('channel_not_found');

        $this->client->send(new Target('nope'), OutboundMessage::text('Hello'));
    }

    public function testThrowsWhenSlackDoesNotAnswerWithJson(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', new Response(['HTTP/1.1 200 OK'], 'Service Unavailable'));

        $this->expectException(SlackException::class);
        $this->expectExceptionMessage('Slack API call [chat.postMessage] failed with error [invalid response].');

        $this->client->send(new Target('C123'), OutboundMessage::text('Hello'));
    }

    public function testKeepsUserMentionsInPlainTextMessagesWhileEscapingMarkup(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700.1']));

        $this->client->send(new Target('C123', '1700.0'), OutboundMessage::text('Reviewed by <@U123> <!here>'));

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertSame('Reviewed by <@U123> &lt;!here&gt;', $body['text']);
    }

    public function testLabelsEmailAddressesInMarkdownSoSlackDoesNotShowTheMailtoLink(): void
    {
        foreach (
            [
            'bare' => ['Mail alice@example.com.', 'Mail [alice@example.com](mailto:alice@example.com).'],
            'bold' => ['Mail **alice@example.com**', 'Mail **[alice@example.com](mailto:alice@example.com)**'],
            'trailing dash' => ['Mail bob@example.co- today', 'Mail bob@example.co- today'],
            'autolink' => ['Mail <alice@example.com>', 'Mail [alice@example.com](mailto:alice@example.com)'],
            'labelled link' => ['[Alice](mailto:alice@example.com)', '[Alice](mailto:alice@example.com)'],
            'inline code' => ['Run `git config user.email alice@example.com`', 'Run `git config user.email alice@example.com`'],
            'fenced code' => ["```\nalice@example.com\n```", "```\nalice@example.com\n```"],
            'url with credentials' => ['https://alice@example.com/repo', 'https://alice@example.com/repo'],
            'slack url link with credentials' => ['<https://alice@example.com/repo>', '<https://alice@example.com/repo>'],
            'mention' => ['Thanks <@U123>', 'Thanks <@U123>'],
            'labelled slack link' => ['Contact **<mailto:support@example.com|support@example.com>**', 'Contact **<mailto:support@example.com|support@example.com>**'],
            'unlabelled slack mailto link' => ['Contact <mailto:ops@example.com>', 'Contact [ops@example.com](mailto:ops@example.com)'],
            'slack url link' => ['See <https://example.com|the docs> or <https://example.com>', 'See <https://example.com|the docs> or <https://example.com>'],
            ] as $label => [$markdown, $expected]
        ) {
            Client::clearMockResponses();
            $this->history = [];
            $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700.1']));

            $this->client->postMarkdown(new Target('C123'), $markdown);

            self::assertCount(1, $this->history, $label);

            $body = $this->httpJsonBody($this->history[0]);

            self::assertSame($expected, $body['markdown_text'], $label);
        }
    }

    public function testReplacesExistingBlocksWhenEditingAMessageIntoMarkdown(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700.1']));

        $target = new Target('C123', '1700.0');
        $this->client->editMarkdown($target, '1700.1', '**Done** <@U123>');

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('chat.update', (string)$this->history[0]->getUri());
        self::assertSame('C123', $body['channel']);
        self::assertSame('1700.1', $body['ts']);
        self::assertSame([['type' => 'markdown', 'text' => '**Done** <@U123>']], $body['blocks']);
        self::assertSame('**Done** <@U123>', $body['text']);
        self::assertArrayNotHasKey('markdown_text', $body);
    }

    public function testLabelsEmailAddressesWhenEditingAMessageIntoMarkdown(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700.1']));

        $this->client->editMarkdown(new Target('C123', '1700.0'), '1700.1', 'Sent to **bob@example.com**');

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertSame([['type' => 'markdown', 'text' => 'Sent to **[bob@example.com](mailto:bob@example.com)**']], $body['blocks']);
    }

    public function testReplacesExistingBlocksWhenEditingAMessageIntoPlainTextOrACard(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700.1']));

        $target = new Target('C123', '1700.0');
        $this->client->edit($target, '1700.1', OutboundMessage::text('Plain'));
        $this->client->edit($target, '1700.1', OutboundMessage::card(Card::new('Card')));

        self::assertCount(2, $this->history);

        $plain = $this->httpJsonBody($this->history[0]);
        $card = $this->httpJsonBody($this->history[1]);

        self::assertStringContainsString('chat.update', (string)$this->history[0]->getUri());
        self::assertSame('Plain', $plain['text']);
        self::assertArrayNotHasKey('blocks', $plain);
        self::assertStringContainsString('chat.update', (string)$this->history[1]->getUri());
        self::assertSame('Card', $card['text']);
        self::assertSame('header', $card['blocks'][0]['type']);
    }

    public function testFetchesThreadHistoryFromConversationsReplies(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/auth.test', $this->slackOk(['user_id' => 'UBOT']));
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['messages' => [
            ['ts' => '1700.0', 'user' => 'U123', 'text' => 'question'],
            ['ts' => '1700.1', 'bot_id' => 'B1', 'text' => 'answer'],
        ]]));

        $messages = iterator_to_array($this->client->listMessages(new Target('C123', '1700.0')));

        self::assertCount(2, $messages);
        self::assertSame('answer', $messages[0]->text);
        self::assertTrue($messages[0]->user->isBot);
        self::assertSame('question', $messages[1]->text);
        self::assertSame('1700.0', $messages[1]->eventId);
        self::assertEqualsWithDelta(1700.0, $messages[1]->sentAt, 0.001);
        self::assertCount(2, $this->history);

        $form = [];
        parse_str((string)$this->history[0]->getBody(), $form);

        self::assertStringContainsString('conversations.replies', (string)$this->history[0]->getUri());
        self::assertStringContainsString('application/x-www-form-urlencoded', $this->history[0]->getHeaderLine('Content-Type'));
        self::assertSame(['channel' => 'C123', 'ts' => '1700.0', 'limit' => '200'], $form);
    }

    public function testRecognizesCurrentBotHistoryWithOneIdentityLookup(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/auth.test', $this->slackOk([
            'user_id' => 'UBOT',
            'bot_id' => 'BSELF',
        ]));
        $this->httpMock('POST', 'https://slack.com/api/conversations.replies', $this->slackOk(['messages' => [
            ['ts' => '1700.0', 'user' => 'UBOT', 'text' => 'by user identity'],
            ['ts' => '1700.1', 'bot_id' => 'BSELF', 'text' => 'by bot identity'],
            ['ts' => '1700.2', 'bot_id' => 'BOTHER', 'text' => 'other bot'],
        ]]));

        $messages = iterator_to_array($this->client->listMessages(new Target('C123', '1700.0')));

        self::assertTrue($messages[2]->user->isSelf);
        self::assertTrue($messages[1]->user->isSelf);
        self::assertFalse($messages[0]->user->isSelf);
        self::assertCount(2, $this->history);
    }

    public function testPaginatesSlackChannelHistoryWithTheResponseCursor(): void
    {
        $nextPage = function ($request, $options): bool {
            $form = [];
            parse_str((string)$request->getBody(), $form);

            return ($form['cursor'] ?? null) === 'next-page';
        };

        $this->httpMock('POST', 'https://slack.com/api/auth.test', $this->slackOk(['user_id' => 'UBOT']));
        Client::addMockResponse('POST', 'https://slack.com/api/conversations.history', $this->slackOk([
            'messages' => [['ts' => '1700.0', 'user' => 'U1', 'text' => 'oldest']],
        ]), ['match' => $nextPage]);
        $this->httpMock('POST', 'https://slack.com/api/conversations.history', $this->slackOk([
            'messages' => [['ts' => '1700.1', 'user' => 'U2', 'text' => 'newest']],
            'response_metadata' => ['next_cursor' => 'next-page'],
        ]));

        $messages = iterator_to_array($this->client->listMessages(new Target('C123')));

        self::assertSame(['newest', 'oldest'], array_map(fn($message): string => $message->text, $messages));
        self::assertCount(3, $this->history);
    }

    public function testStopsPaginatingSlackChannelHistoryOnceTheReaderHasEnoughMessages(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/auth.test', $this->slackOk(['user_id' => 'UBOT', 'bot_id' => 'BSELF']));
        $this->httpMock('POST', 'https://slack.com/api/conversations.history', $this->slackOk([
            'messages' => [['ts' => '1700.1', 'user' => 'U1', 'text' => 'page 1']],
            'response_metadata' => ['next_cursor' => 'cursor-1'],
        ]));
        $this->httpMock('POST', 'https://slack.com/api/conversations.history', $this->slackOk([
            'messages' => [['ts' => '1700.0', 'user' => 'U1', 'text' => 'page 2']],
            'response_metadata' => ['next_cursor' => ''],
        ]));

        $read = [];

        foreach ($this->client->listMessages(new Target('C123')) as $message) {
            $read[] = $message->text;

            break;
        }

        self::assertSame(['page 1'], $read);

        $historyCalls = 0;

        foreach ($this->history as $request) {
            if (str_contains((string)$request->getUri(), 'conversations.history')) {
                $historyCalls++;
            }
        }

        self::assertSame(1, $historyCalls);
        self::assertCount(2, $this->history);
    }

    public function testStopsPaginatingSlackThreadHistoryAtTheMessageCeiling(): void
    {
        $historyPage = fn(int $page, int $count): array => array_map(
            fn(int $index): array => ['ts' => "170{$page}.{$index}", 'user' => 'U1', 'text' => "page {$page} message {$index}"],
            range(1, $count),
        );

        $lastPage = function ($request, $options): bool {
            $form = [];
            parse_str((string)$request->getBody(), $form);

            return ($form['limit'] ?? null) === '100';
        };

        $this->httpMock('POST', 'https://slack.com/api/auth.test', $this->slackOk(['user_id' => 'UBOT', 'bot_id' => 'BSELF']));
        Client::addMockResponse('POST', 'https://slack.com/api/conversations.replies', $this->slackOk([
            'messages' => $historyPage(3, 100),
            'response_metadata' => ['next_cursor' => 'cursor-3'],
        ]), ['match' => $lastPage]);
        $this->httpMock('POST', 'https://slack.com/api/conversations.replies', $this->slackOk([
            'messages' => $historyPage(1, 200),
            'response_metadata' => ['next_cursor' => 'cursor-1'],
        ]));
        $this->httpMock('POST', 'https://slack.com/api/conversations.replies', $this->slackOk([
            'messages' => $historyPage(2, 200),
            'response_metadata' => ['next_cursor' => 'cursor-2'],
        ]));

        $messages = iterator_to_array($this->client->listMessages(new Target('C123', '1700.0')));

        self::assertCount(SlackClient::MAX_MESSAGES, $messages);

        $repliesCalls = 0;
        $limitedCall = false;

        foreach ($this->history as $request) {
            if (!str_contains((string)$request->getUri(), 'conversations.replies')) {
                continue;
            }

            $repliesCalls++;

            $form = [];
            parse_str((string)$request->getBody(), $form);

            $limitedCall = $limitedCall || ($form['limit'] ?? null) === '100';
        }

        self::assertSame(3, $repliesCalls);
        self::assertTrue($limitedCall);
    }

    public function testAsksSlackForChannelMessagesOlderThanACursorInOneRequest(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/auth.test', $this->slackOk(['user_id' => 'UBOT', 'bot_id' => 'BSELF']));
        $this->httpMock('POST', 'https://slack.com/api/conversations.history', $this->slackOk(['messages' => [
            ['ts' => '1700.4', 'user' => 'U1', 'text' => 'fourth'],
            ['ts' => '1700.3', 'user' => 'U1', 'text' => 'third'],
        ]]));

        $messages = iterator_to_array($this->client->listMessages(new Target('C123'), 2, '1700.5'));

        self::assertSame(['fourth', 'third'], array_map(fn($message): string => $message->text, $messages));
        self::assertCount(2, $this->history);

        $form = [];
        parse_str((string)$this->history[0]->getBody(), $form);

        self::assertSame(['channel' => 'C123', 'latest' => '1700.5', 'limit' => '2'], $form);
    }

    public function testBoundsAThreadReadToTheNewestMessagesWhenSlackPagesAgainstTheGrain(): void
    {
        $historyPage = fn(int $page, int $count): array => array_map(
            fn(int $index): array => ['ts' => "170{$page}.{$index}", 'user' => 'U1', 'text' => "page {$page} message {$index}"],
            range(1, $count),
        );

        $lastPage = function ($request, $options): bool {
            $form = [];
            parse_str((string)$request->getBody(), $form);

            return ($form['limit'] ?? null) === '100';
        };

        $this->httpMock('POST', 'https://slack.com/api/auth.test', $this->slackOk(['user_id' => 'UBOT', 'bot_id' => 'BSELF']));
        Client::addMockResponse('POST', 'https://slack.com/api/conversations.replies', $this->slackOk([
            'messages' => $historyPage(3, 100),
            'response_metadata' => ['next_cursor' => 'cursor-3'],
        ]), ['match' => $lastPage]);
        $this->httpMock('POST', 'https://slack.com/api/conversations.replies', $this->slackOk([
            'messages' => $historyPage(1, 200),
            'response_metadata' => ['next_cursor' => 'cursor-1'],
        ]));
        $this->httpMock('POST', 'https://slack.com/api/conversations.replies', $this->slackOk([
            'messages' => $historyPage(2, 200),
            'response_metadata' => ['next_cursor' => 'cursor-2'],
        ]));

        $messages = iterator_to_array($this->client->listMessages(new Target('C123', '1700.0'), 3, '1700.999'));

        self::assertSame(
            ['page 3 message 100', 'page 3 message 99', 'page 3 message 98'],
            array_map(fn($message): string => $message->text, $messages),
        );

        $repliesCalls = 0;
        $latest = null;

        foreach ($this->history as $request) {
            if (!str_contains((string)$request->getUri(), 'conversations.replies')) {
                continue;
            }

            $repliesCalls++;

            $form = [];
            parse_str((string)$request->getBody(), $form);

            $latest ??= $form['latest'] ?? null;
        }

        self::assertSame(3, $repliesCalls);
        self::assertSame('1700.999', $latest);
    }

    public function testStopsPaginatingWhenTheHistoryRepeatsACursor(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk([
            'messages' => [],
            'response_metadata' => ['next_cursor' => 'stuck'],
        ]));

        self::assertSame([], iterator_to_array($this->client->listMessages(new Target('C123'))));
        self::assertCount(2, $this->history);
    }

    public function testFetchesChannelInformationIncludingThePlatformPayload(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/conversations.info', $this->slackOk(['channel' => [
            'id' => 'C123',
            'name' => 'general',
            'is_im' => false,
            'num_members' => 42,
        ]]));

        $info = $this->client->getChannel('C123');

        self::assertSame('C123', $info->id);
        self::assertSame('general', $info->name);
        self::assertFalse($info->isDirectMessage);
        self::assertSame(42, $info->memberCount);
        self::assertCount(1, $this->history);

        $form = [];
        parse_str((string)$this->history[0]->getBody(), $form);

        self::assertStringContainsString('conversations.info', (string)$this->history[0]->getUri());
        self::assertStringContainsString('application/x-www-form-urlencoded', $this->history[0]->getHeaderLine('Content-Type'));
        self::assertSame('C123', $form['channel']);
        self::assertSame('1', $form['include_num_members']);
    }

    public function testFindsAChannelByNameAcrossEveryPageOfTheConversationList(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/conversations.list', $this->slackOk([
            'channels' => [['id' => 'C1', 'name' => 'random']],
            'response_metadata' => ['next_cursor' => 'page-two'],
        ]));
        $this->httpMock('POST', 'https://slack.com/api/conversations.list', $this->slackOk([
            'channels' => [['id' => 'C2', 'name' => 'incidents']],
            'response_metadata' => ['next_cursor' => ''],
        ]));

        self::assertSame('C2', $this->client->findChannel('#incidents')->id);
        self::assertCount(2, $this->history);

        $form = [];
        parse_str((string)$this->history[0]->getBody(), $form);

        self::assertStringContainsString('conversations.list', (string)$this->history[0]->getUri());
        self::assertSame('public_channel,private_channel', $form['types']);
    }

    public function testReturnsNothingWhenNoChannelCarriesTheName(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/conversations.list', $this->slackOk([
            'channels' => [['id' => 'C1', 'name' => 'random']],
        ]));

        self::assertNull($this->client->findChannel('#incidents'));
    }

    public function testFallsBackToPublicChannelsWhenThePrivateChannelScopeIsMissing(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/conversations.list', $this->slackError('missing_scope'));
        $this->httpMock('POST', 'https://slack.com/api/conversations.list', $this->slackOk([
            'channels' => [['id' => 'C2', 'name' => 'incidents']],
        ]));

        self::assertSame('C2', $this->client->findChannel('#incidents')->id);
        self::assertCount(2, $this->history);

        $form = [];
        parse_str((string)$this->history[1]->getBody(), $form);

        self::assertStringContainsString('conversations.list', (string)$this->history[1]->getUri());
        self::assertSame('public_channel', $form['types']);
    }

    public function testSurfacesAChannelLookupThatFailedForAnyOtherReason(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/conversations.list', $this->slackError('invalid_auth'));

        $this->expectException(SlackException::class);

        $this->client->findChannel('#incidents');
    }

    public function testStopsPaginatingWhenTheConversationListRepeatsACursor(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/conversations.list', $this->slackOk([
            'channels' => [['id' => 'C1', 'name' => 'random']],
            'response_metadata' => ['next_cursor' => 'stuck'],
        ]));

        self::assertNull($this->client->findChannel('#incidents'));
        self::assertCount(2, $this->history);
    }

    public function testFindsAUserByHandleAcrossEveryPageOfTheUserList(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/users.list', $this->slackOk([
            'members' => [['id' => 'U1', 'name' => 'acmejane']],
            'response_metadata' => ['next_cursor' => 'page-two'],
        ]));
        $this->httpMock('POST', 'https://slack.com/api/users.list', $this->slackOk([
            'members' => [['id' => 'U2', 'name' => 'acmeops', 'profile' => ['display_name' => 'Acme Ops']]],
            'response_metadata' => ['next_cursor' => ''],
        ]));

        $user = $this->client->findUser('@acmeops');

        self::assertSame('U2', $user->id);
        self::assertSame('Acme Ops', $user->name);
        self::assertSame('acmeops', $user->username);
        self::assertCount(2, $this->history);
        self::assertStringContainsString('users.list', (string)$this->history[0]->getUri());
    }

    public function testFindsAUserByDisplayNameAndSkipsDeletedAccounts(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/users.list', $this->slackOk(['members' => [
            ['id' => 'U1', 'name' => 'acmeops', 'deleted' => true],
            ['id' => 'U2', 'name' => 'acmesam', 'profile' => ['display_name' => 'acmeops']],
        ]]));

        $user = $this->client->findUser('@acmeops');

        self::assertSame('U2', $user->id);
        self::assertSame('acmeops', $user->name);
        self::assertSame('acmesam', $user->username);
    }

    public function testReturnsNothingWhenNoUserCarriesTheHandle(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/users.list', $this->slackOk([
            'members' => [['id' => 'U1', 'name' => 'acmejane']],
        ]));

        self::assertNull($this->client->findUser('@acmeops'));
    }

    public function testPrefersTheHandleOwnerOverAnyoneWhoCopiedItIntoADisplayName(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/users.list', $this->slackOk([
            'members' => [['id' => 'U9', 'name' => 'acmeimposter', 'profile' => ['display_name' => 'acmeops']]],
            'response_metadata' => ['next_cursor' => 'page-two'],
        ]));
        $this->httpMock('POST', 'https://slack.com/api/users.list', $this->slackOk([
            'members' => [['id' => 'U2', 'name' => 'acmeops']],
            'response_metadata' => ['next_cursor' => ''],
        ]));

        $user = $this->client->findUser('@acmeops');

        self::assertSame('U2', $user->id);
        self::assertNull($user->name);
        self::assertSame('acmeops', $user->username);
    }

    public function testResolvesNobodyWhenMoreThanOneDisplayNameCarriesTheName(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/users.list', $this->slackOk(['members' => [
            ['id' => 'U1', 'name' => 'acmesam', 'profile' => ['display_name' => 'acmeops']],
            ['id' => 'U9', 'name' => 'acmeimposter', 'profile' => ['display_name' => 'acmeops']],
        ]]));

        self::assertNull($this->client->findUser('@acmeops'));
    }

    public function testRendersSlackUserMentions(): void
    {
        self::assertSame('<@U123>', $this->client->mention('U123'));
    }

    public function testFetchesAUserProfile(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['user' => [
            'id' => 'U123',
            'name' => 'acmejane',
            'real_name' => 'Acme Jane',
            'is_bot' => false,
            'profile' => ['display_name' => 'Acme'],
        ]]));

        $user = $this->client->getUser('U123');

        self::assertSame('U123', $user->id);
        self::assertSame('Acme', $user->name);
        self::assertSame('acmejane', $user->username);
        self::assertFalse($user->isBot);
        self::assertCount(1, $this->history);

        $form = [];
        parse_str((string)$this->history[0]->getBody(), $form);

        self::assertStringContainsString('users.info', (string)$this->history[0]->getUri());
        self::assertSame('U123', $form['user']);
    }

    public function testFallsBackToTheRealNameAndReturnsNullForUnknownUsers(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/users.info', $this->slackOk(['user' => [
            'id' => 'U124',
            'name' => 'acmesam',
            'real_name' => 'Acme Sam',
            'profile' => ['display_name' => ''],
        ]]));
        $this->httpMock('POST', 'https://slack.com/api/users.info', $this->slackError('user_not_found'));

        self::assertSame('Acme Sam', $this->client->getUser('U124')->name);
        self::assertNull($this->client->getUser('U999'));
        self::assertCount(2, $this->history);
    }

    public function testPostsAnEphemeralReplyToAFreshThreadAtTheChannelLevel(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/conversations.replies', $this->slackOk(['messages' => [
            ['ts' => '1700000000.000100', 'user' => 'U123', 'text' => 'question'],
        ]]));
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['message_ts' => '1700000000.000600']));

        $this->client->postEphemeral(new Target('C123', '1700000000.000100'), new UserRef('U123'), OutboundMessage::text('Only you can see this.'));

        $bodies = $this->bodies('chat.postEphemeral');

        self::assertCount(1, $bodies);
        self::assertSame('C123', $bodies[0]['channel']);
        self::assertSame('U123', $bodies[0]['user']);
        self::assertArrayNotHasKey('thread_ts', $bodies[0]);
    }

    public function testPostsAnEphemeralReplyIntoAThreadThatAlreadyHasReplies(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/conversations.replies', $this->slackOk(['messages' => [
            ['ts' => '1700000000.000000', 'user' => 'U123', 'text' => 'question'],
            ['ts' => '1700000000.000100', 'bot_id' => 'B1', 'text' => 'answer'],
        ]]));
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['message_ts' => '1700000000.000600']));

        $this->client->postEphemeral(new Target('C123', '1700000000.000000'), new UserRef('U123'), OutboundMessage::text('Only you can see this.'));

        $bodies = $this->bodies('chat.postEphemeral');

        self::assertCount(1, $bodies);
        self::assertSame('1700000000.000000', $bodies[0]['thread_ts']);
    }

    public function testPostsAnEphemeralReplyIntoAFreshThreadOnceTheBotHasReplied(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/conversations.replies', $this->slackOk(['messages' => [
            ['ts' => '1700000000.000100', 'user' => 'U123', 'text' => 'question'],
            ['ts' => '1700000000.000200', 'bot_id' => 'B1', 'text' => 'On it.'],
        ]]));
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['message_ts' => '1700000000.000600']));

        $this->client->postEphemeral(new Target('C123', '1700000000.000100'), new UserRef('U123'), OutboundMessage::text('Only you can see this.'));

        $bodies = $this->bodies('chat.postEphemeral');

        self::assertCount(1, $bodies);
        self::assertSame('1700000000.000100', $bodies[0]['thread_ts']);
    }

    public function testPostsAnEphemeralMessageToAChannelWithoutAThread(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['message_ts' => '1700000000.000600']));

        $sent = $this->client->postEphemeral(new Target('C123'), new UserRef('U123'), OutboundMessage::text('Only you can see this.'));

        $bodies = $this->bodies('chat.postEphemeral');

        self::assertSame('1700000000.000600', $sent->id);
        self::assertCount(1, $bodies);
        self::assertArrayNotHasKey('thread_ts', $bodies[0]);
        self::assertCount(1, $this->history);
    }

    public function testRoutesEphemeralRecipientsThroughSend(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/conversations.replies', $this->slackOk(['messages' => [
            ['ts' => '1700000000.000100', 'user' => 'U123', 'text' => 'question'],
        ]]));
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['message_ts' => '1700000000.000600']));

        $message = new OutboundMessage('Only you can see this.', ephemeralUser: new UserRef('U123'));
        $this->client->send(new Target('C123', '1700000000.000100'), $message);

        self::assertCount(1, $this->bodies('chat.postEphemeral'));
    }

    public function testSendsAnEphemeralReplyInADirectMessageAsARegularMessage(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700000000.000600']));

        $this->client->postEphemeral(
            new Target('D123', '1700000000.000200', true),
            new UserRef('U123'),
            OutboundMessage::text('Only you can see this.'),
        );

        self::assertSame([], $this->bodies('chat.postEphemeral'));

        $sent = null;

        foreach ($this->history as $request) {
            if (str_contains((string)$request->getUri(), 'chat.postMessage')) {
                $sent = $this->httpJsonBody($request);
            }
        }

        self::assertNotNull($sent);
        self::assertSame('D123', $sent['channel']);
        self::assertSame('1700000000.000200', $sent['thread_ts']);
        self::assertSame('Only you can see this.', $sent['text']);
    }

    public function testDownloadsAFileWithTheBotToken(): void
    {
        $this->httpMock('GET', 'https://files.slack.com/*', new Response(['HTTP/1.1 200 OK'], 'PNGDATA'));

        $contents = $this->client->downloadAttachment(
            new AttachmentRef('F1', 'https://files.slack.com/files-pri/T1-F1/a.png', 'image/png'),
            1024,
            10,
        );

        self::assertSame('PNGDATA', $contents);

        $fileRequest = null;

        foreach ($this->history as $request) {
            if (str_contains((string)$request->getUri(), 'files.slack.com')) {
                $fileRequest = $request;
            }
        }

        self::assertNotNull($fileRequest);
        self::assertSame('Bearer xoxb-test', $fileRequest->getHeaderLine('Authorization'));
    }

    public function testRefusesToDownloadFromAHostThatIsNotSlack(): void
    {
        foreach (
            [
            'http://169.254.169.254/latest/meta-data/',
            'https://169.254.169.254/latest/meta-data/',
            'https://files.slack.com.evil.test/f',
            'http://files.slack.com/f',
            ] as $url
        ) {
            try {
                $this->client->downloadAttachment(new AttachmentRef('F1', $url, 'image/png'), 1024, 10);

                self::fail('The untrusted host was not refused: ' . $url);
            } catch (SlackAttachmentException $attachmentException) {
                self::assertStringContainsString('untrusted host', $attachmentException->getMessage(), $url);
            }
        }
    }

    public function testRejectsTheSignInPageSlackReturnsWithoutTheFilesReadScope(): void
    {
        $this->httpMock('GET', 'https://files.slack.com/*', new Response(
            ['HTTP/1.1 200 OK', 'Content-Type: text/html; charset=utf-8'],
            '<html><head><title>Sign in</title></head></html>',
        ));

        $this->expectException(SlackAttachmentException::class);
        $this->expectExceptionMessage('files:read');

        $this->client->downloadAttachment(new AttachmentRef('F1', 'https://files.slack.com/f', 'image/png'), 1024, 10);
    }

    public function testAbortsADownloadWhoseBodyExceedsTheMaximum(): void
    {
        $this->httpMock('GET', 'https://files.slack.com/*', new Response(['HTTP/1.1 200 OK'], str_repeat('a', 5000)));

        $this->expectException(SlackAttachmentTooLargeException::class);
        $this->expectExceptionMessage('exceeds the configured maximum size');

        $this->client->downloadAttachment(new AttachmentRef('F1', 'https://files.slack.com/f', 'image/png'), 16, 10);
    }

    public function testAbortsADownloadTheServerDeclaresAsTooLargeBeforeReadingIt(): void
    {
        $this->httpMock('GET', 'https://files.slack.com/*', new Response(
            ['HTTP/1.1 200 OK', 'Content-Length: 99999'],
            'a',
        ));

        $this->expectException(SlackAttachmentTooLargeException::class);
        $this->expectExceptionMessage('exceeds the configured maximum size');

        $this->client->downloadAttachment(new AttachmentRef('F1', 'https://files.slack.com/f', 'image/png'), 16, 10);
    }

    public function testKeepsATextFileWhoseFirstBytesLookLikeMarkup(): void
    {
        $this->httpMock('GET', 'https://files.slack.com/*', new Response(
            ['HTTP/1.1 200 OK', 'Content-Type: text/plain'],
            '<html> is how you open a page',
        ));

        self::assertSame(
            '<html> is how you open a page',
            $this->client->downloadAttachment(new AttachmentRef('F1', 'https://files.slack.com/f', 'text/plain'), 1024, 10),
        );
    }

    public function testRefusesTheRedirectSlackAnswersWithWhenTheTokenCannotReadFiles(): void
    {
        $this->httpMock('GET', 'https://files.slack.com/*', new Response(
            ['HTTP/1.1 302 Found', 'Location: https://slack.com/signin'],
            '',
        ));

        $this->expectException(SlackAttachmentException::class);
        $this->expectExceptionMessage('status [302]');

        $this->client->downloadAttachment(new AttachmentRef('F1', 'https://files.slack.com/f', 'image/png'), 1024, 10);
    }

    public function testUploadsAFileThroughTheExternalUploadFlow(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/files.getUploadURLExternal', $this->slackOk([
            'upload_url' => 'https://files.slack.com/upload/v1/abc',
            'file_id' => 'F999',
        ]));
        $this->httpMock('POST', 'https://files.slack.com/upload/*', new Response(['HTTP/1.1 200 OK'], 'OK'));
        $this->httpMock('POST', 'https://slack.com/api/files.completeUploadExternal', $this->slackOk(['files' => [[
            'id' => 'F999',
            'shares' => ['public' => ['C123' => [['ts' => '1700.5']]]],
        ]]]));

        $sent = $this->client->sendAttachment(
            new Target('C123', '1700.0'),
            new OutboundAttachment('report.pdf', 'application/pdf', 'report bytes'),
            'Latest numbers',
        );

        self::assertSame('1700.5', $sent->id);
        self::assertCount(3, $this->history);

        $upload = (string)$this->history[1]->getBody();
        $complete = $this->httpJsonBody($this->history[2]);

        self::assertStringContainsString('files.slack.com/upload/v1/abc', (string)$this->history[1]->getUri());
        self::assertStringContainsString('multipart/form-data', $this->history[1]->getHeaderLine('Content-Type'));
        self::assertStringContainsString('filename="report.pdf"', $upload);
        self::assertStringContainsString('report bytes', $upload);
        self::assertStringContainsString('files.completeUploadExternal', (string)$this->history[2]->getUri());
        self::assertSame('C123', $complete['channel_id']);
        self::assertSame('1700.0', $complete['thread_ts']);
        self::assertSame('Latest numbers', $complete['initial_comment']);
    }

    public function testRefusesAnUploadUrlThatIsNotOnASlackHost(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/files.getUploadURLExternal', $this->slackOk([
            'upload_url' => 'https://evil.test/upload',
            'file_id' => 'F999',
        ]));

        $this->expectException(SlackAttachmentException::class);
        $this->expectExceptionMessage('untrusted attachment upload URL');

        $this->client->sendAttachment(new Target('C123'), new OutboundAttachment('a.txt', 'text/plain', 'x'));
    }

    public function testFallsBackToTheFileIdWhenSlackSharesNoTimestamp(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/files.getUploadURLExternal', $this->slackOk([
            'upload_url' => 'https://files.slack.com/upload/v1/abc',
            'file_id' => 'F999',
        ]));
        $this->httpMock('POST', 'https://files.slack.com/upload/*', new Response(['HTTP/1.1 200 OK'], 'OK'));
        $this->httpMock('POST', 'https://slack.com/api/files.completeUploadExternal', $this->slackOk(['files' => [['id' => 'F999']]]));

        $sent = $this->client->sendAttachment(new Target('C123'), new OutboundAttachment('report.pdf', 'application/pdf', 'report bytes'));

        self::assertSame('F999', $sent->id);
    }

    public function testSharesAnUploadIntoAPrivateChannel(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/files.getUploadURLExternal', $this->slackOk([
            'upload_url' => 'https://files.slack.com/upload/v1/abc',
            'file_id' => 'F999',
        ]));
        $this->httpMock('POST', 'https://files.slack.com/upload/*', new Response(['HTTP/1.1 200 OK'], 'OK'));
        $this->httpMock('POST', 'https://slack.com/api/files.completeUploadExternal', $this->slackOk(['files' => [[
            'id' => 'F999',
            'shares' => ['private' => ['C123' => [['ts' => '1700.9']]]],
        ]]]));

        $sent = $this->client->sendAttachment(new Target('C123'), new OutboundAttachment('report.pdf', 'application/pdf', 'report bytes'));

        self::assertSame('1700.9', $sent->id);
    }

    public function testWaitsOutAShortRateLimitAndSendsAgain(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackRateLimited('ratelimited', 1));
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700.1']));

        $sent = $this->client->send(new Target('C123'), OutboundMessage::text('Hello'));

        self::assertSame('1700.1', $sent->id);
        self::assertCount(2, $this->history);
    }

    public function testThrowsTheRetryAfterOfARateLimitTooLongToWaitOut(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackRateLimited('ratelimited', 30));

        try {
            $this->client->send(new Target('C123'), OutboundMessage::text('Hello'));

            self::fail('The rate limit was not thrown.');
        } catch (SlackRateLimitedException $slackRateLimitedException) {
            self::assertSame(30, $slackRateLimitedException->retryAfter());
            self::assertSame(
                'Slack API call [chat.postMessage] failed with status [429] and error [ratelimited].',
                $slackRateLimitedException->getMessage(),
            );
        }

        self::assertCount(1, $this->history);
    }

    public function testTreatsAPostingLimitAsARateLimit(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackRateLimited('rate_limited', 60, 200));

        try {
            $this->client->send(new Target('C123'), OutboundMessage::text('Hello'));

            self::fail('The rate limit was not thrown.');
        } catch (SlackRateLimitedException $slackRateLimitedException) {
            self::assertSame(60, $slackRateLimitedException->retryAfter());
        }

        self::assertCount(1, $this->history);
    }

    public function testWaitsOutAShortPostingLimitAndSendsAgain(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackRateLimited('rate_limited', 2, 200));
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700.1']));

        $sent = $this->client->send(new Target('C123'), OutboundMessage::text('Hello'));

        self::assertSame('1700.1', $sent->id);
        self::assertCount(2, $this->history);
    }

    public function testThrowsAPostingLimitThatIsStillInPlaceAfterWaitingItOut(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackRateLimited('rate_limited', 2, 200));

        try {
            $this->client->send(new Target('C123'), OutboundMessage::text('Hello'));

            self::fail('The rate limit was not thrown.');
        } catch (SlackRateLimitedException $slackRateLimitedException) {
            self::assertSame(2, $slackRateLimitedException->retryAfter());
        }

        self::assertCount(2, $this->history);
    }

    public function testSendsARequestAtMostThreeTimesWhenRateLimitsOfBothShapesFollowEachOther(): void
    {
        $this->httpMock('POST', 'https://slack.com/*', $this->slackRateLimited('ratelimited', 1));
        $this->httpMock('POST', 'https://slack.com/*', $this->slackRateLimited('rate_limited', 1, 200));
        $this->httpMock('POST', 'https://slack.com/*', $this->slackRateLimited('ratelimited', 1));
        $this->httpMock('POST', 'https://slack.com/*', $this->slackOk(['ts' => '1700.1']));

        try {
            $this->client->send(new Target('C123'), OutboundMessage::text('Hello'));

            self::fail('The rate limit was not thrown.');
        } catch (SlackRateLimitedException $slackRateLimitedException) {
            self::assertSame(1, $slackRateLimitedException->retryAfter());
        }

        self::assertCount(3, $this->history);
    }

    public function testThrowsEveryRateLimitWhenWaitingInlineIsTurnedOff(): void
    {
        $client = new SlackClient('xoxb-test', null, 0);

        $this->httpMock('POST', 'https://slack.com/*', $this->slackRateLimited('ratelimited', 1));

        try {
            $client->send(new Target('C123'), OutboundMessage::text('Hello'));

            self::fail('The rate limit was not thrown.');
        } catch (SlackRateLimitedException $slackRateLimitedException) {
            self::assertSame(1, $slackRateLimitedException->retryAfter());
        }

        self::assertCount(1, $this->history);
    }
}
