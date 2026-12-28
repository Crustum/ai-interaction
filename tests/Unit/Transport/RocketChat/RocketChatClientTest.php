<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\RocketChat;

use Cake\Http\Client\Response;
use Crustum\AiInteraction\Card\Card;
use Crustum\AiInteraction\Card\Field;
use Crustum\AiInteraction\Card\Fields;
use Crustum\AiInteraction\Test\Transport\TransportTestCase;
use Crustum\AiInteraction\Transport\Contract\OutboundMessage;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\RocketChat\RocketChatClient;
use Crustum\AiInteraction\Transport\RocketChat\RocketChatException;
use Crustum\AiInteraction\Transport\RocketChat\RocketChatRateLimitedException;
use Crustum\AiInteraction\Transport\RocketChat\RocketChatRequestException;

/**
 * Rocket.Chat REST client coverage.
 *
 * Ports Panifex `RocketChatApiTest` (message/result envelopes, im.create /
 * im.list fallback, cooldown) plus the `explain` map, and adds AiDialog
 * `SendingTest` / `HistoryTest` shaped cases (send, card attachments, edit,
 * delete, history) against the real REST endpoints — no invented behavior.
 */
final class RocketChatClientTest extends TransportTestCase
{
    /**
     * Successful Rocket.Chat REST envelope.
     *
     * @param array<string, mixed> $fields Response fields.
     * @return \Cake\Http\Client\Response Mocked response.
     */
    private function rocketOk(array $fields): Response
    {
        return new Response(['HTTP/1.1 200 OK', 'Content-Type: application/json'], (string)json_encode(['success' => true, ...$fields]));
    }

    /**
     * Failed Rocket.Chat REST envelope.
     *
     * @param string $error Server error message.
     * @return \Cake\Http\Client\Response Mocked response.
     */
    private function rocketError(string $error): Response
    {
        return new Response(['HTTP/1.1 200 OK', 'Content-Type: application/json'], (string)json_encode(['success' => false, 'error' => $error]));
    }

    /**
     * Client under test.
     *
     * @return \Crustum\AiInteraction\Transport\RocketChat\RocketChatClient Client.
     */
    private function client(): RocketChatClient
    {
        return new RocketChatClient('https://chat.example.com', 'botid', 'token');
    }

    public function testPostMessageReadsIdFromMessageEnvelope(): void
    {
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.sendMessage', $this->rocketOk([
            'message' => ['_id' => 'mid1', 'rid' => 'room1', 'msg' => 'hi'],
        ]));

        self::assertSame('mid1', $this->client()->postMessage('room1', 'hi'));
    }

    public function testPostMessageAcceptsLegacyResultEnvelope(): void
    {
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.sendMessage', $this->rocketOk([
            'result' => ['_id' => 'mid2'],
        ]));

        self::assertSame('mid2', $this->client()->postMessage('room1', 'hi'));
    }

    public function testPostMessageFailsWhenNeitherEnvelopeCarriesId(): void
    {
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.sendMessage', $this->rocketOk([]));

        $this->expectExceptionMessage('did not return a message id');
        $this->client()->postMessage('room1', 'hi');
    }

    public function testSendPostsChatSendMessageWithRoomAndMarkdown(): void
    {
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.sendMessage', $this->rocketOk([
            'message' => ['_id' => 'm1'],
        ]));

        $sent = $this->client()->send(new Target('room1'), OutboundMessage::text('Hello'));

        self::assertSame('m1', $sent->id);
        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('chat.sendMessage', (string)$this->history[0]->getUri());
        self::assertSame('room1', $body['message']['rid']);
        self::assertSame('Hello', $body['message']['msg']);
        self::assertSame('botid', $this->history[0]->getHeaderLine('X-User-Id'));
        self::assertSame('token', $this->history[0]->getHeaderLine('X-Auth-Token'));
    }

    public function testSendPostsCardsAsAttachmentsWithFallbackText(): void
    {
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.sendMessage', $this->rocketOk([
            'message' => ['_id' => 'm2'],
        ]));

        $this->client()->send(new Target('room1'), OutboundMessage::card(
            Card::new('Hi')->withChildren(new Fields(new Field('env', 'prod'))),
        ));

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('*Hi*', $body['message']['msg']);
        self::assertArrayHasKey('attachments', $body['message']);
    }

    public function testEditPostsChatUpdate(): void
    {
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.update', $this->rocketOk([]));

        $this->client()->edit(new Target('room1'), 'm1', OutboundMessage::text('Hello again'));

        self::assertCount(1, $this->history);

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('chat.update', (string)$this->history[0]->getUri());
        self::assertSame('room1', $body['roomId']);
        self::assertSame('m1', $body['msgId']);
        self::assertSame('Hello again', $body['text']);
    }

    public function testDeletePostsChatDelete(): void
    {
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.delete', $this->rocketOk([]));

        $this->client()->delete(new Target('room1'), 'm1');

        $body = $this->httpJsonBody($this->history[0]);

        self::assertStringContainsString('chat.delete', (string)$this->history[0]->getUri());
        self::assertSame('room1', $body['roomId']);
        self::assertSame('m1', $body['msgId']);
    }

    public function testOpenDirectMessageCreatesByUsername(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/users.info?userId=u1', $this->rocketOk([
            'user' => ['username' => 'ann'],
        ]));
        $this->httpMock('POST', 'https://chat.example.com/api/v1/im.create', $this->rocketOk([
            'room' => ['_id' => 'dm1'],
        ]));

        $client = $this->client();

        self::assertSame('dm1', $client->openDirectMessage('u1'));

        $body = $this->httpJsonBody($this->history[1]);

        self::assertSame(['username' => 'ann'], $body);
    }

    public function testOpenDirectMessageFindsExistingRoomWhenCreateRefuses(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/users.info?userId=u1', $this->rocketOk([
            'user' => ['username' => 'ann'],
        ]));
        $this->httpMock('POST', 'https://chat.example.com/api/v1/im.create', $this->rocketError('duplicate'));
        $this->httpMock('GET', 'https://chat.example.com/api/v1/im.list', $this->rocketOk([
            'ims' => [
                ['_id' => 'other', 'usernames' => ['bob', 'panifex']],
                ['_id' => 'dm9', 'usernames' => ['ann', 'panifex']],
            ],
        ]));

        self::assertSame('dm9', $this->client()->openDirectMessage('u1'));
    }

    public function testOpenDirectMessageFailsWhenUsernameCannotBeResolved(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/users.info?userId=u1', $this->rocketOk([
            'user' => [],
        ]));

        $this->expectExceptionMessage('Could not resolve a username for u1');
        $this->client()->openDirectMessage('u1');
    }

    public function testRateLimitRefusalCoolsUpdatesDownQuietly(): void
    {
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.update', $this->rocketError(
            'Error, too many requests. Please slow down. You must wait 30 seconds before trying this endpoint again.',
        ));

        $client = $this->client();

        try {
            $client->updateMessage('room1', 'm1', 'hi');
            self::fail('Expected a rate-limit refusal.');
        } catch (RocketChatRateLimitedException $rocketChatRateLimitedException) {
            self::assertSame(30, $rocketChatRateLimitedException->retryAfter());
        }

        $client->updateMessage('room1', 'm1', 'hi');

        self::assertCount(1, $this->history);
    }

    public function testWaitsOutAShortFloodAndSendsAgain(): void
    {
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.sendMessage', $this->rocketError(
            'Error, too many requests. Please slow down. You must wait 2 seconds before trying this endpoint again.',
        ));
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.sendMessage', $this->rocketOk([
            'message' => ['_id' => 'm3'],
        ]));

        $sent = $this->client()->send(new Target('room1'), OutboundMessage::text('hi'));

        self::assertSame('m3', $sent->id);
        self::assertCount(2, $this->history);
    }

    public function testLongFloodThrowsRateLimitedWithRetryAfter(): void
    {
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.sendMessage', $this->rocketError(
            'Error, too many requests. Please slow down. You must wait 30 seconds before trying this endpoint again.',
        ));

        try {
            $this->client()->send(new Target('room1'), OutboundMessage::text('hi'));
            self::fail('Expected a rate-limit refusal.');
        } catch (RocketChatRateLimitedException $rocketChatRateLimitedException) {
            self::assertSame(30, $rocketChatRateLimitedException->retryAfter());
            self::assertSame(200, $rocketChatRateLimitedException->response()->getStatusCode());
        }

        self::assertCount(1, $this->history);
    }

    public function testRefusalThrowsRequestExceptionCarryingTheResponse(): void
    {
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.sendMessage', $this->rocketError('Not allowed'));

        try {
            $this->client()->send(new Target('room1'), OutboundMessage::text('hi'));
            self::fail('Expected a server refusal.');
        } catch (RocketChatRequestException $rocketChatRequestException) {
            self::assertStringContainsString('not a member', $rocketChatRequestException->getMessage());
            self::assertSame(200, $rocketChatRequestException->response()->getStatusCode());
        }
    }

    public function testConfigGuardsThrowTypedExceptions(): void
    {
        foreach (
            [
            ['', 'botid', 'token'],
            ['https://chat.example.com', '', 'token'],
            ['https://chat.example.com', 'botid', ''],
            ] as [$serverUrl, $userId, $authToken]
        ) {
            try {
                new RocketChatClient($serverUrl, $userId, $authToken);
                self::fail('Expected a missing config refusal.');
            } catch (RocketChatException) {
            }
        }
    }

    public function testExplainMapsKnownFailuresToFixes(): void
    {
        self::assertStringContainsString('not a member', RocketChatClient::explain('Not allowed'));
        self::assertStringContainsString('user id is wrong', RocketChatClient::explain('Invalid user'));
        self::assertStringContainsString('token is wrong', RocketChatClient::explain('Unauthorized'));
        self::assertSame('boom', RocketChatClient::explain('boom'));
    }

    public function testSendSurfacesServerRefusalWithFix(): void
    {
        $this->httpMock('POST', 'https://chat.example.com/api/v1/chat.sendMessage', $this->rocketError('Not allowed'));

        try {
            $this->client()->send(new Target('room1'), OutboundMessage::text('hi'));
            self::fail('Expected a server refusal.');
        } catch (RocketChatRequestException $rocketChatRequestException) {
            self::assertStringContainsString('Not allowed', $rocketChatRequestException->getMessage());
            self::assertStringContainsString('not a member', $rocketChatRequestException->getMessage());
            self::assertSame(200, $rocketChatRequestException->response()->getStatusCode());
        }
    }

    public function testUserNameFallsBackToIdWhenLookupFails(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/users.info?userId=u1', $this->rocketError('Invalid user'));

        self::assertSame('u1', $this->client()->userName('u1'));
    }

    public function testUserNamePrefersDisplayName(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/users.info?userId=u1', $this->rocketOk([
            'user' => ['username' => 'ann', 'name' => 'Ann'],
        ]));

        self::assertSame('Ann', $this->client()->userName('u1'));
    }

    public function testListMessagesReturnsHistoryEnvelopes(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/channels.messages?roomId=room1&count=50&offset=0', $this->rocketOk([
            'messages' => [
                [
                    '_id' => 'm1',
                    'rid' => 'room1',
                    'msg' => 'question',
                    'ts' => ['$date' => 1700000000000],
                    'u' => ['_id' => 'u1', 'username' => 'ann'],
                ],
                [
                    '_id' => 'm2',
                    'rid' => 'room1',
                    'msg' => '<@botid> answer',
                    'ts' => ['$date' => 1700000001000],
                    'u' => ['_id' => 'u2', 'username' => 'bob'],
                ],
            ],
        ]));

        $messages = $this->client()->listMessages(new Target('room1'));

        self::assertCount(2, $messages);
        self::assertSame('question', $messages[0]->text);
        self::assertSame('answer', $messages[1]->text);
        self::assertSame('room1', $messages[0]->target->channelId);
        self::assertSame('m1', $messages[0]->eventId);
        self::assertSame(1700000000.0, $messages[0]->sentAt);
        self::assertCount(1, $this->history);
        self::assertStringContainsString('channels.messages', (string)$this->history[0]->getUri());
    }

    public function testListMessagesFallsBackToGroupsHistory(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/channels.messages?roomId=room1&count=50&offset=0', $this->rocketError('error-room-not-found'));
        $this->httpMock('GET', 'https://chat.example.com/api/v1/groups.history?roomId=room1&count=50&offset=0', $this->rocketOk([
            'messages' => [
                [
                    '_id' => 'm9',
                    'rid' => 'room1',
                    'msg' => 'hello',
                    'ts' => ['$date' => 1700000000000],
                    'u' => ['_id' => 'u1', 'username' => 'ann'],
                ],
            ],
        ]));

        $messages = $this->client()->listMessages(new Target('room1'));

        self::assertCount(1, $messages);
        self::assertSame('m9', $messages[0]->eventId);
        self::assertCount(2, $this->history);
        self::assertStringContainsString('groups.history', (string)$this->history[1]->getUri());
    }

    public function testMeReadsTheAuthenticatedUser(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/me', $this->rocketOk([
            'username' => 'bot',
            '_id' => 'botid',
        ]));

        $me = $this->client()->me();

        self::assertSame('bot', $me['username']);
        self::assertCount(1, $this->history);
        self::assertStringContainsString('/api/v1/me', (string)$this->history[0]->getUri());
    }

    public function testRoomInfoFallsBackFromChannelsToGroups(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/channels.info?roomId=room1', $this->rocketError('error-room-not-found'));
        $this->httpMock('GET', 'https://chat.example.com/api/v1/groups.info?roomId=room1', $this->rocketOk([
            'group' => ['_id' => 'room1', 'name' => 'support'],
        ]));

        $info = $this->client()->roomInfo('room1');

        self::assertSame('room1', $info['group']['_id']);
        self::assertCount(2, $this->history);
        self::assertStringContainsString('channels.info', (string)$this->history[0]->getUri());
        self::assertStringContainsString('groups.info', (string)$this->history[1]->getUri());
    }

    public function testRoomInfoRefusesAnEmptyRoom(): void
    {
        $this->expectException(RocketChatException::class);
        $this->expectExceptionMessage('No Rocket.Chat room id');

        $this->client()->roomInfo('  ');
    }

    public function testListRoomsMergesChannelsAndGroups(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/channels.list', $this->rocketOk([
            'channels' => [
                ['_id' => 'r2', 'name' => 'support'],
                ['_id' => '', 'name' => 'broken'],
            ],
        ]));
        $this->httpMock('GET', 'https://chat.example.com/api/v1/groups.list', $this->rocketOk([
            'groups' => [
                ['_id' => 'r1', 'name' => 'general'],
            ],
        ]));

        $rooms = $this->client()->listRooms();

        self::assertSame(
            [
                ['id' => 'r1', 'name' => 'general'],
                ['id' => 'r2', 'name' => 'support'],
            ],
            $rooms,
        );
    }

    public function testListRoomsReturnsEmptyWhenBothCallsRefuse(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/channels.list', $this->rocketError('Unauthorized'));
        $this->httpMock('GET', 'https://chat.example.com/api/v1/groups.list', $this->rocketError('Unauthorized'));

        self::assertSame([], $this->client()->listRooms());
    }

    public function testListDirectRoomsReturnsDmRooms(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/im.list', $this->rocketOk([
            'ims' => [
                ['_id' => 'dm1', 'usernames' => ['ann', 'bot']],
                ['_id' => '', 'usernames' => ['broken']],
            ],
        ]));

        self::assertSame(
            [['id' => 'dm1', 'name' => 'DM: ann, bot']],
            $this->client()->listDirectRooms(),
        );
    }

    public function testListDiscussionsReturnsOnlyChildrenOfWatchedRooms(): void
    {
        $this->httpMock('GET', 'https://chat.example.com/api/v1/rooms.get', $this->rocketOk([
            'update' => [
                ['_id' => 'd1', 'fname' => 'Help', 'prid' => 'room1'],
                ['_id' => 'd2', 'fname' => 'Other', 'prid' => 'room9'],
                ['_id' => '', 'prid' => 'room1'],
            ],
        ]));

        self::assertSame(
            [['id' => 'd1', 'name' => 'Help']],
            $this->client()->listDiscussions(['room1']),
        );
        self::assertSame([], $this->client()->listDiscussions([]));
    }

    public function testLoginReturnsCredentialsFromStatusEnvelope(): void
    {
        $this->httpMock(
            'POST',
            'https://chat.example.com/api/v1/login',
            new Response(
                ['HTTP/1.1 200 OK', 'Content-Type: application/json'],
                (string)json_encode(['status' => 'success', 'data' => ['userId' => 'u1', 'authToken' => 't1']]),
            ),
        );

        $credentials = RocketChatClient::login('https://chat.example.com', 'bot', 'secret');

        self::assertSame(['userId' => 'u1', 'authToken' => 't1'], $credentials);
        self::assertCount(1, $this->history);
        self::assertSame(['user' => 'bot', 'password' => 'secret'], $this->httpJsonBody($this->history[0]));
    }

    public function testLoginRefusesInvalidCredentials(): void
    {
        $this->httpMock(
            'POST',
            'https://chat.example.com/api/v1/login',
            new Response(
                ['HTTP/1.1 200 OK', 'Content-Type: application/json'],
                (string)json_encode(['status' => 'error', 'error' => 'Unauthorized']),
            ),
        );

        $this->expectException(RocketChatException::class);
        $this->expectExceptionMessage('/api/v1/login');

        RocketChatClient::login('https://chat.example.com', 'bot', 'wrong');
    }

    public function testLoginRequiresServerUrlUsernameAndPassword(): void
    {
        $this->expectException(RocketChatException::class);
        $this->expectExceptionMessage('needs a server URL');

        RocketChatClient::login('', 'bot', 'secret');
    }
}
