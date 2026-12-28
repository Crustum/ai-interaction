<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Teams;

use Cake\Http\Client;
use Cake\Http\Client\Response;
use Crustum\AiInteraction\Card\Actions;
use Crustum\AiInteraction\Card\Button;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Contract\RateLimit;
use Crustum\AiInteraction\Transport\Contract\UserRef;
use Crustum\AiInteraction\Transport\Teams\RateLimitedException;
use Crustum\AiInteraction\Transport\Teams\TeamsClient;
use Crustum\AiInteraction\Transport\Teams\TeamsException;
use Crustum\AiInteraction\Transport\Teams\TeamsRequestException;
use Override;
use Psr\Http\Message\RequestInterface;

/**
 * Teams send, edit, delete, and status coverage.
 *
 * Ports upstream Feature/Drivers/Teams/SendingTest. The Connector REST
 * posts markdown, Adaptive Cards, edits, deletes, and typing indicators
 * with a cached Entra token and a single 401 refresh.
 */
final class TeamsClientTest extends TeamsTransportTestCase
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->teamsFake();
    }

    public function testPostsMarkdownIntoTheReplyChainWithACachedClientCredentialsToken(): void
    {
        $sent = $this->client->send($this->target(), OutboundMessage::text('Again'));
        $this->client->sendMarkdown($this->target(), '**Done**');

        self::assertSame('reply-1', $sent->id);

        $requests = collection($this->connectorRequests())->toList();

        self::assertCount(2, $requests);
        self::assertSame('https://smba.trafficmanager.net/teams/v3/conversations/19%3Ageneral%40thread.tacv2%3Bmessageid%3D1699999999999/activities', (string)$requests[0]->getUri());
        self::assertSame('Bearer bot-token', $requests[0]->getHeaderLine('Authorization'));

        $bodies = collection($requests)->map(fn(RequestInterface $request): array => $this->httpJsonBody($request))->toList();

        self::assertSame('plain', $bodies[0]['textFormat'] ?? null);
        self::assertSame('Again', $bodies[0]['text'] ?? null);
        self::assertSame('markdown', $bodies[1]['textFormat'] ?? null);
        self::assertSame('**Done**', $bodies[1]['text'] ?? null);

        $tokens = collection($this->history)->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), 'login.microsoftonline.com'))->toList();

        self::assertCount(1, $tokens);
        self::assertSame('https://login.microsoftonline.com/tenant-1/oauth2/v2.0/token', (string)$tokens[0]->getUri());
    }

    public function testUsesTheMultiTenantTokenEndpointWithoutATenantId(): void
    {
        $client = $this->newClient(['tenantId' => '']);
        $this->teamsFake();

        $client->send($this->target(), OutboundMessage::text('Hi'));

        $token = collection($this->history)->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), 'login.microsoftonline.com'))->first();

        self::assertSame('https://login.microsoftonline.com/botframework.com/oauth2/v2.0/token', (string)$token?->getUri());
    }

    public function testSendsCardsAsAdaptiveCardAttachments(): void
    {
        $card = Card::new('Refund')->withChildren(Actions::new(Button::new('approve')->withLabel('Approve')->withValue('1042')));

        $this->client->send($this->target(), OutboundMessage::card($card));

        $request = collection($this->connectorRequests())->first();

        self::assertSame('application/vnd.microsoft.card.adaptive', $this->httpJsonBody($request)['attachments'][0]['contentType'] ?? null);
        self::assertSame('Refund', $this->httpJsonBody($request)['attachments'][0]['content']['body'][0]['text'] ?? null);
    }

    public function testTurnsTeamsMentionsIntoMentionEntities(): void
    {
        $mention = $this->client->mention(new UserRef('29:jane', null, 'Jane & Co'));

        $this->client->sendMarkdown($this->target(), "Hi {$mention}");

        self::assertSame('<at id="29:jane">Jane &amp; Co</at>', (string)$mention);

        $request = collection($this->connectorRequests())->first();
        $body = $this->httpJsonBody($request);

        self::assertSame('Hi <at>Jane &amp; Co</at>', $body['text'] ?? null);
        self::assertSame([['id' => '29:jane', 'name' => 'Jane & Co']], array_map(fn(array $entity): array => $entity['mentioned'], $body['entities'] ?? []));
    }

    public function testEditsDeletesAndShowsTypingOnTheActivity(): void
    {
        $this->client->edit($this->target(), 'reply-1', OutboundMessage::text('Updated'));
        $this->client->delete($this->target(), 'reply-1');
        $this->client->updateStatus($this->target(), 'Thinking...');
        $this->client->updateStatus($this->target(), 'idle');

        $requests = collection($this->connectorRequests())->toList();

        self::assertSame('PUT', $requests[0]->getMethod());
        self::assertStringEndsWith('/activities/reply-1', (string)$requests[0]->getUri());
        self::assertSame('reply-1', $this->httpJsonBody($requests[0])['id'] ?? null);
        self::assertSame('Updated', $this->httpJsonBody($requests[0])['text'] ?? null);
        self::assertSame('DELETE', $requests[1]->getMethod());
        self::assertStringEndsWith('/activities/reply-1', (string)$requests[1]->getUri());
        self::assertSame('typing', $this->httpJsonBody($requests[2])['type'] ?? null);
        self::assertCount(3, $requests);
    }

    public function testRefreshesTheTokenOnceWhenTeamsRejectsIt(): void
    {
        Client::clearMockResponses();
        $this->httpMock('POST', 'https://login.microsoftonline.com/*', $this->teamsJson(['access_token' => 'bot-token', 'expires_in' => 3600]));
        $this->httpMock('POST', 'https://smba.trafficmanager.net/*', $this->teamsJson(['error' => ['message' => 'expired']], 401));
        $this->httpMock('POST', 'https://smba.trafficmanager.net/*', $this->teamsJson(['id' => 'reply-2']));

        self::assertSame('reply-2', $this->client->send($this->target(), OutboundMessage::text('Hi'))->id);
        self::assertCount(2, collection($this->history)->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), 'login.microsoftonline.com'))->toList());
    }

    public function testReportsFailedApiCallsAndRateLimits(): void
    {
        Client::clearMockResponses();
        $this->httpMock('POST', 'https://login.microsoftonline.com/*', $this->teamsJson(['access_token' => 'bot-token', 'expires_in' => 3600]));
        $this->httpMock('POST', 'https://smba.trafficmanager.net/*', $this->teamsJson(['error' => ['message' => 'Conversation not found']], 404));

        try {
            $this->client->send($this->target(), OutboundMessage::text('Hi'));

            self::fail('Expected TeamsRequestException.');
        } catch (TeamsRequestException $teamsRequestException) {
            self::assertStringContainsString('failed with status [404] and error [Conversation not found]', $teamsRequestException->getMessage());
        }

        Client::clearMockResponses();
        TeamsClient::clearCache();
        $this->httpMock('POST', 'https://login.microsoftonline.com/*', $this->teamsJson(['access_token' => 'bot-token', 'expires_in' => 3600]));
        $response = new Response(['HTTP/1.1 429 Response', 'Retry-After: 30'], (string)json_encode([]));
        $this->httpMock('POST', 'https://smba.trafficmanager.net/*', $response);

        try {
            $this->client->send($this->target(), OutboundMessage::text('Hi'));

            self::fail('Expected RateLimitedException.');
        } catch (RateLimitedException $rateLimitedException) {
            self::assertSame(30, $rateLimitedException->retryAfter());
        }
    }

    public function testReportsARejectedOrEmptyTokenResponse(): void
    {
        Client::clearMockResponses();
        $this->httpMock('POST', 'https://login.microsoftonline.com/*', $this->teamsJson(['error' => 'invalid_client'], 401));

        try {
            $this->client->send($this->target(), OutboundMessage::text('Hi'));

            self::fail('Expected TeamsRequestException.');
        } catch (TeamsRequestException $teamsRequestException) {
            self::assertStringContainsString('status [401] and error [invalid_client]', $teamsRequestException->getMessage());
        }

        Client::clearMockResponses();
        TeamsClient::clearCache();
        $this->httpMock('POST', 'https://login.microsoftonline.com/*', $this->teamsJson(['token_type' => 'Bearer']));

        $this->expectException(TeamsException::class);
        $this->expectExceptionMessage('Microsoft Entra did not issue a Teams bot token.');

        $this->client->send($this->target(), OutboundMessage::text('Hi'));
    }

    public function testWaitsOutShortRateLimitsInline(): void
    {
        Client::clearMockResponses();
        TeamsClient::clearCache();
        $this->httpMock('POST', 'https://login.microsoftonline.com/*', $this->teamsJson(['access_token' => 'bot-token', 'expires_in' => 3600]));
        $this->httpMock('POST', 'https://smba.trafficmanager.net/*', new Response(['HTTP/1.1 429 Response', 'Retry-After: 0'], (string)json_encode([])));
        $this->httpMock('POST', 'https://smba.trafficmanager.net/*', $this->teamsJson(['id' => 'reply-1']));

        self::assertSame('reply-1', $this->client->send($this->target(), OutboundMessage::text('Hi'))->id);
        self::assertTrue(RateLimit::waitsOut(0, 5));
    }
}
