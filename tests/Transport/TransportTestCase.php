<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Transport;

use Cake\Event\EventManager;
use Cake\Http\Client;
use Cake\Http\Client\Response;
use Closure;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * Base test case for transport tests.
 *
 * Owns HTTP mock lifecycle and payload fixtures. No AiDialog TestApp,
 * no Thread helpers — shared code asserts Target/InboundEnvelope/SentRef.
 */
abstract class TransportTestCase extends TestCase
{
    /**
     * Captured outgoing requests.
     *
     * @var list<\Psr\Http\Message\RequestInterface>
     */
    protected array $history = [];

    /**
     * HTTP listener to detach after each test.
     *
     * @var ?\Closure
     */
    private ?Closure $httpListener = null;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        Client::clearMockResponses();
        $this->history = [];
        $listener = function ($event): void {
            $this->history[] = $event->getRequest();
        };
        $this->httpListener = $listener;
        EventManager::instance()->on('HttpClient.beforeSend', $listener);
    }

    /**
     * @inheritDoc
     */
    protected function tearDown(): void
    {
        if ($this->httpListener instanceof Closure) {
            EventManager::instance()->off('HttpClient.beforeSend', $this->httpListener);
        }

        Client::clearMockResponses();
        parent::tearDown();
    }

    /**
     * Fake a platform API response.
     *
     * @param string $method Request method.
     * @param string $url URL pattern with optional trailing wildcard.
     * @param \Cake\Http\Client\Response $response Mocked response.
     * @return void
     */
    protected function httpMock(string $method, string $url, Response $response, ?callable $match = null): void
    {
        Client::addMockResponse(
            $method,
            $url,
            $response,
            $match === null ? [] : ['match' => $match],
        );
    }

    /**
     * Decoded JSON body of a captured request.
     *
     * @param \Psr\Http\Message\RequestInterface $request Captured request.
     * @return array<string, mixed>
     */
    protected function httpJsonBody(RequestInterface $request): array
    {
        /** @var array<string, mixed> $body */
        $body = json_decode((string)$request->getBody(), true) ?? [];

        return $body;
    }

    /**
     * Transport payload fixture.
     *
     * @param string $name Payload name, relative to tests/Fixtures/Transport.
     * @return array<string, mixed>
     */
    protected function transportPayload(string $name): array
    {
        $file = TESTS . 'Fixtures/Transport/' . $name . '.json';
        if (!is_file($file)) {
            throw new RuntimeException(sprintf('Transport fixture not found: %s (requested "%s")', $file, $name));
        }
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new RuntimeException(sprintf('Transport fixture unreadable: %s', $file));
        }
        $payload = json_decode($contents, true);
        if (!is_array($payload)) {
            throw new RuntimeException(sprintf('Transport fixture invalid JSON: %s (%s)', $file, json_last_error_msg()));
        }
        /** @var array<string, mixed> $payload */

        return $payload;
    }

    /**
     * Successful Slack API response.
     *
     * @param array<string, mixed> $result Response fields.
     * @return \Cake\Http\Client\Response
     */
    protected function slackOk(array $result): Response
    {
        return new Response(['HTTP/1.1 200 OK', 'Content-Type: application/json'], (string)json_encode(['ok' => true, ...$result]));
    }

    /**
     * Successful Telegram API envelope.
     *
     * @param mixed $result Envelope result.
     * @return \Cake\Http\Client\Response
     */
    protected function apiOk(mixed $result): Response
    {
        return new Response(['HTTP/1.1 200 OK', 'Content-Type: application/json'], (string)json_encode(['ok' => true, 'result' => $result]));
    }
}
