<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\SlackSocket;

use Crustum\AiInteraction\Test\Transport\TransportTestCase;
use Crustum\AiInteraction\Transport\Slack\SlackClient;
use Crustum\AiInteraction\Transport\Slack\SlackException;
use Crustum\AiInteraction\Transport\Slack\SlackWebhookParser;
use Crustum\AiInteraction\Transport\SlackSocket\SlackSocketConnection;
use Crustum\AiInteraction\Transport\SlackSocket\SlackSocketMode;
use RuntimeException;

/**
 * Socket Mode transport coverage.
 *
 * Ports the Panifex Socket Mode protocol: instant acknowledgement, routing
 * of all three envelope types, disconnect handling, and reconnect backoff.
 * Webhook parity is new: the same message reads identically whichever way
 * in it came.
 */
final class SocketModeTest extends TransportTestCase
{
    private SlackWebhookParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = new SlackWebhookParser('UBOT', 'BSELF', 'A123');
    }

    private function client(): SlackClient
    {
        return new SlackClient('xoxb-test', appToken: 'xapp-test');
    }

    private function socketUrl(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/apps.connections.open', $this->slackOk(['url' => 'wss://wss.slack.com/link']));
    }

    /**
     * Socket envelope around a payload.
     *
     * @param array<string, mixed> $payload Socket Mode payload.
     */
    private function envelope(string $type, array $payload, string $envelopeId = 'e1'): string
    {
        return (string)json_encode(['envelope_id' => $envelopeId, 'type' => $type, 'payload' => $payload]);
    }

    public function testReceivesEventsApiEnvelopesAndAcksThem(): void
    {
        $this->socketUrl();
        $connection = new FakeSlackSocketConnection([$this->envelope('events_api', $this->transportPayload('slack/app_mention'))]);
        $mode = new SlackSocketMode($this->client(), $this->parser, fn(string $url): SlackSocketConnection => $connection);

        $envelopes = $mode->receive(1);

        self::assertCount(1, $envelopes);
        self::assertTrue($envelopes[0]->isMention);
        self::assertSame('C123', $envelopes[0]->target->channelId);
        self::assertSame('help me with the deploy', $envelopes[0]->text);
        self::assertSame([['envelope_id' => 'e1']], array_map(fn(string $sent): array => json_decode($sent, true), $connection->sent));
    }

    public function testRoutesInteractiveAndSlashCommandEnvelopes(): void
    {
        $this->socketUrl();
        $connection = new FakeSlackSocketConnection([
            $this->envelope('interactive', $this->transportPayload('slack/block_actions'), 'e2'),
            $this->envelope('slash_commands', $this->transportPayload('slack/slash_command'), 'e3'),
        ]);
        $mode = new SlackSocketMode($this->client(), $this->parser, fn(string $url): SlackSocketConnection => $connection);

        $envelopes = $mode->receive(5);

        self::assertCount(2, $envelopes);
        self::assertSame('approve-refund', $envelopes[0]->action['actionId']);
        self::assertSame('status', $envelopes[1]->action['actionId']);
        self::assertSame('production', $envelopes[1]->text);
        self::assertCount(2, $connection->sent);
    }

    public function testIgnoresUnknownEnvelopeTypesAndMalformedMessages(): void
    {
        $this->socketUrl();
        $connection = new FakeSlackSocketConnection([
            'not json at all',
            (string)json_encode(['type' => 'hello']),
            $this->envelope('events_api', $this->transportPayload('slack/channel_message')),
        ]);
        $mode = new SlackSocketMode($this->client(), $this->parser, fn(string $url): SlackSocketConnection => $connection);

        $envelopes = $mode->receive(1);

        self::assertCount(1, $envelopes);
        self::assertSame('deploy api to production', $envelopes[0]->text);
        self::assertCount(1, $connection->sent);
    }

    public function testHandlesDisconnectByClosingAndContinuing(): void
    {
        $this->socketUrl();
        $connection = new FakeSlackSocketConnection([
            (string)json_encode(['envelope_id' => 'e0', 'type' => 'disconnect', 'reason' => 'warning']),
            $this->envelope('events_api', $this->transportPayload('slack/channel_message')),
        ]);
        $connects = 0;
        $mode = new SlackSocketMode(
            $this->client(),
            $this->parser,
            function (string $url) use ($connection, &$connects): SlackSocketConnection {
                $connects++;

                return $connection;
            },
        );

        $envelopes = $mode->receive(1);

        self::assertCount(1, $envelopes);
        self::assertTrue($connection->closed);
        self::assertSame(2, $connects);
    }

    public function testWebhookAndSocketEnvelopesMatchForTheSameMessage(): void
    {
        $this->socketUrl();
        $payload = $this->transportPayload('slack/app_mention');
        $connection = new FakeSlackSocketConnection([$this->envelope('events_api', $payload)]);
        $mode = new SlackSocketMode($this->client(), $this->parser, fn(string $url): SlackSocketConnection => $connection);

        [$webhook] = $this->parser->parse($payload);
        [$socket] = $mode->receive(1);

        self::assertSame($webhook->target->channelId, $socket->target->channelId);
        self::assertSame($webhook->target->threadId, $socket->target->threadId);
        self::assertSame($webhook->target->directMessage, $socket->target->directMessage);
        self::assertSame($webhook->user->id, $socket->user->id);
        self::assertSame($webhook->user->isBot, $socket->user->isBot);
        self::assertSame($webhook->user->isSelf, $socket->user->isSelf);
        self::assertSame($webhook->text, $socket->text);
        self::assertSame($webhook->raw, $socket->raw);
        self::assertSame($webhook->eventId, $socket->eventId);
        self::assertSame($webhook->sentAt, $socket->sentAt);
        self::assertSame($webhook->isMention, $socket->isMention);
    }

    public function testThrowsWhenSlackReturnsNoSocketUrl(): void
    {
        $this->httpMock('POST', 'https://slack.com/api/apps.connections.open', $this->slackOk([]));

        $mode = new SlackSocketMode($this->client(), $this->parser, fn(string $url): SlackSocketConnection => new FakeSlackSocketConnection());

        $this->expectException(SlackException::class);
        $this->expectExceptionMessage('Socket Mode URL');

        $mode->receive(1);
    }

    public function testBacksOffAfterASocketFailure(): void
    {
        $this->socketUrl();
        $connection = new class implements SlackSocketConnection {
            public function receive(float $timeout): ?string
            {
                throw new RuntimeException('Connection timed out');
            }

            public function send(string $payload): void
            {
            }

            public function close(): void
            {
            }
        };
        $connects = 0;
        $mode = new SlackSocketMode(
            $this->client(),
            $this->parser,
            function (string $url) use ($connection, &$connects): SlackSocketConnection {
                $connects++;

                return $connection;
            },
        );

        try {
            $mode->receive(1);

            self::fail('The socket failure was not thrown.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('Connection timed out', $runtimeException->getMessage());
        }

        self::assertSame([], $mode->receive(1));
        self::assertSame(1, $connects);
    }

    public function testThrowsWhenNoAppTokenIsConfigured(): void
    {
        $mode = new SlackSocketMode(new SlackClient('xoxb-test'), $this->parser, fn(string $url): SlackSocketConnection => new FakeSlackSocketConnection());

        $this->expectException(SlackException::class);
        $this->expectExceptionMessage('app-level token');

        $mode->receive(1);
    }
}
