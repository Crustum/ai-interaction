<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Telegram;

use Cake\Http\Client;
use Cake\Http\Client\Response;
use Crustum\AiInteraction\Test\Transport\TransportTestCase;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Telegram\TelegramClient;
use Crustum\AiInteraction\Transport\Telegram\TelegramWebhookParser;
use Crustum\AiInteraction\Transport\TelegramPoll\TelegramPoll;

/**
 * Shared Telegram transport test helpers.
 *
 * Extends the frozen Phase 0 {@see \Crustum\AiInteraction\Test\Transport\TransportTestCase}
 * with the failed-envelope helper the AiDialog Pest suite provided as
 * `apiError`, plus Telegram client and poll construction. Owned by the
 * Telegram agent; the frozen base stays untouched.
 */
abstract class TelegramTestCase extends TransportTestCase
{
    /**
     * Failed Telegram API envelope.
     *
     * @param string $description Failure description.
     * @param int $status Response status.
     * @param array<string, mixed> $extra Extra envelope fields.
     * @return \Cake\Http\Client\Response
     */
    protected function apiError(string $description, int $status, array $extra = []): Response
    {
        return new Response(
            ["HTTP/1.1 {$status} Error", 'Content-Type: application/json'],
            (string)json_encode(['ok' => false, 'description' => $description, ...$extra]),
        );
    }

    /**
     * Mock a response matched on the JSON request body.
     *
     * The frozen base only matches on method and URL; Telegram tests need
     * per-method bodies (getChat for two chats, upload sequences), so this
     * reaches for the Cake `match` option directly.
     *
     * @param string $method Request method.
     * @param string $url URL pattern with optional trailing wildcard.
     * @param \Cake\Http\Client\Response $response Mocked response.
     * @param callable $match Request matcher.
     * @return void
     */
    protected function httpMockBody(string $method, string $url, Response $response, callable $match): void
    {
        Client::addMockResponse($method, $url, $response, ['match' => $match]);
    }

    /**
     * Telegram client under test.
     *
     * @param string $token Bot token.
     * @return \Crustum\AiInteraction\Transport\Telegram\TelegramClient
     */
    protected function telegramClient(string $token = 'test-token'): TelegramClient
    {
        return new TelegramClient($token);
    }

    /**
     * Telegram webhook parser under test.
     *
     * @param string $botUsername Bot username without a leading @.
     * @param \Crustum\AiInteraction\Transport\Telegram\TelegramClient|null $client Bot API client.
     * @return \Crustum\AiInteraction\Transport\Telegram\TelegramWebhookParser
     */
    protected function telegramParser(string $botUsername = 'acme_bot', ?TelegramClient $client = null): TelegramWebhookParser
    {
        return new TelegramWebhookParser($botUsername, $client);
    }

    /**
     * Telegram long-poll transport under test.
     *
     * @param \Crustum\AiInteraction\Transport\Telegram\TelegramClient|null $client Bot API client.
     * @param string $botUsername Bot username without a leading @.
     * @param int $offset Offset of the next update.
     * @param int $startedAt Unix timestamp the session started at.
     * @return \Crustum\AiInteraction\Transport\TelegramPoll\TelegramPoll
     */
    protected function telegramPoll(
        ?TelegramClient $client = null,
        string $botUsername = 'acme_bot',
        int $offset = 0,
        int $startedAt = 0,
    ): TelegramPoll {
        return new TelegramPoll($client ?? $this->telegramClient(), $this->telegramParser($botUsername, $client), $offset, $startedAt);
    }

    /**
     * Telegram message target.
     *
     * @param string $channelId Chat id.
     * @param string|null $threadId Forum topic id.
     * @return \Crustum\AiInteraction\Transport\Contract\Target
     */
    protected function telegramTarget(string $channelId = '12345', ?string $threadId = null): Target
    {
        return new Target($channelId, $threadId);
    }
}
