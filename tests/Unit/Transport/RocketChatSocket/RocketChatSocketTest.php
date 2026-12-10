<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\RocketChatSocket;

use Crustum\AiInteraction\Transport\RocketChat\RocketChatException;
use Crustum\AiInteraction\Transport\RocketChatSocket\RocketChatSocket;
use PHPUnit\Framework\TestCase;

/**
 * Rocket.Chat DDP subscription coverage.
 *
 * Ports the `RealtimeRocketChatApi` protocol cases that survive without a
 * network: room subscription bookkeeping, websocket URL derivation, ping /
 * pong handling, and `changed` events carrying a single message or a list
 * of messages. Cooldown, `im.create` fallback and `explain` live in the
 * REST client tests.
 */
final class RocketChatSocketTest extends TestCase
{
    public function testSubscribeTracksRoomsWithoutDuplicates(): void
    {
        $ddp = new RocketChatSocket('https://chat.example.com', 'botid', 'token');

        self::assertSame([], $ddp->rooms());

        $ddp->subscribe('room1');
        $ddp->subscribe('room1');
        $ddp->subscribe('');
        $ddp->subscribe('room2');

        self::assertSame(['room1', 'room2'], $ddp->rooms());
        self::assertSame('room1', $ddp->room());
    }

    public function testConstructorSeedsFirstRoom(): void
    {
        $ddp = new RocketChatSocket('https://chat.example.com', 'botid', 'token', 'room1');

        self::assertSame(['room1'], $ddp->rooms());
        self::assertSame('room1', $ddp->room());
    }

    public function testWebsocketUrlMapsHttpToWsAndHttpsToWss(): void
    {
        $plain = new RocketChatSocket('http://chat.example.com', 'botid', 'token');
        $secure = new RocketChatSocket('https://chat.example.com/subpath/', 'botid', 'token', 'room1');

        self::assertSame('ws://chat.example.com/websocket', $plain->websocketUrl());
        self::assertSame('wss://chat.example.com/subpath/websocket', $secure->websocketUrl());
    }

    public function testMessagesFromSingleMessageObject(): void
    {
        $message = ['_id' => 'm1', 'rid' => 'room1', 'msg' => 'hi'];

        $frame = [
            'msg' => 'changed',
            'collection' => 'stream-room-messages',
            'fields' => ['args' => [$message]],
        ];

        self::assertSame([$message], RocketChatSocket::messagesFrom($frame));
    }

    public function testMessagesFromListOfMessages(): void
    {
        $first = ['_id' => 'm1', 'rid' => 'room1', 'msg' => 'one'];
        $second = ['_id' => 'm2', 'rid' => 'room1', 'msg' => 'two'];

        $frame = [
            'msg' => 'changed',
            'collection' => 'stream-room-messages',
            'fields' => ['args' => [[$first, $second]]],
        ];

        self::assertSame([$first, $second], RocketChatSocket::messagesFrom($frame));
    }

    public function testMessagesFromIgnoresFramesWithoutMessages(): void
    {
        self::assertSame([], RocketChatSocket::messagesFrom(['msg' => 'ping']));
        self::assertSame([], RocketChatSocket::messagesFrom([
            'msg' => 'changed',
            'collection' => 'other-collection',
            'fields' => ['args' => [['_id' => 'm1']]],
        ]));
        self::assertSame([], RocketChatSocket::messagesFrom([
            'msg' => 'changed',
            'collection' => 'stream-room-messages',
            'fields' => ['args' => ['nope']],
        ]));
    }

    public function testPongEchoesPingIdWhenPresent(): void
    {
        self::assertSame(['msg' => 'pong', 'id' => '7'], RocketChatSocket::pongFor(['msg' => 'ping', 'id' => '7']));
        self::assertSame(['msg' => 'pong'], RocketChatSocket::pongFor(['msg' => 'ping']));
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
                new RocketChatSocket($serverUrl, $userId, $authToken);
                self::fail('Expected a missing config refusal.');
            } catch (RocketChatException) {
            }
        }
    }

    public function testWebsocketUrlRefusesNonUrls(): void
    {
        $socket = new RocketChatSocket('not-a-url', 'botid', 'token');

        $this->expectException(RocketChatException::class);

        $socket->websocketUrl();
    }
}
