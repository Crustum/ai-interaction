<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Teams;

use Cake\Http\Client;
use Cake\Http\Client\Response;
use Crustum\AiInteraction\Test\Transport\TransportTestCase;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Teams\TeamsClient;
use Crustum\AiInteraction\Transport\Teams\TeamsWebhookParser;
use Psr\Http\Message\RequestInterface;

/**
 * Teams transport test case.
 *
 * Owns the process cache reset plus the Bot Framework fakes. Request
 * history and payload fixtures come from the shared TransportTestCase.
 */
abstract class TeamsTransportTestCase extends TransportTestCase
{
    /**
     * Teams client under test.
     *
     * @var \Crustum\AiInteraction\Transport\Teams\TeamsClient
     */
    protected TeamsClient $client;

    /**
     * Webhook parser under test.
     *
     * @var \Crustum\AiInteraction\Transport\Teams\TeamsWebhookParser
     */
    protected TeamsWebhookParser $parser;

    /**
     * Signing keys served by the OpenID fake.
     *
     * @var array<int, array<string, mixed>>
     */
    protected array $keys = [];

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        TeamsClient::clearCache();
        $this->client = $this->newClient();
        $this->parser = new TeamsWebhookParser($this->client);
        $this->keys = [['kid' => 'key-1', 'x5c' => [static::signingCertificate()], 'endorsements' => ['msteams']]];
    }

    /**
     * Teams client with the given option overrides.
     *
     * @param array<string, mixed> $options Client option overrides
     * @return \Crustum\AiInteraction\Transport\Teams\TeamsClient
     */
    protected function newClient(array $options = []): TeamsClient
    {
        return new TeamsClient(array_merge([
            'connection' => 'teams',
            'clientId' => 'app-id',
            'clientSecret' => 'secret',
            'tenantId' => 'tenant-1',
            'cacheStore' => 'ai_interaction',
        ], $options));
    }

    /**
     * Signing key pair for RS256 verification in tests.
     *
     * @return array{private: string, x5c: string}
     */
    protected static function signingKey(): array
    {
        static $key = null;

        if ($key === null) {
            $private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'teams'], $private), null, $private, 1);
            openssl_x509_export($certificate, $pem);
            openssl_pkey_export($private, $privatePem);

            $key = [
                'private' => $privatePem,
                'x5c' => (string)preg_replace('/-----[^-]+-----|\s/', '', $pem),
            ];
        }

        return $key;
    }

    /**
     * Signing certificate for the OpenID fake.
     *
     * @return string
     */
    protected static function signingCertificate(): string
    {
        return static::signingKey()['x5c'];
    }

    /**
     * Signed Bot Framework bearer token.
     *
     * @param array<string, mixed> $claims Claim overrides
     * @param array<string, mixed> $headers Header overrides
     * @param string|null $privateKey Signing key, test key by default
     * @return string
     */
    protected static function teamsToken(array $claims = [], array $headers = [], ?string $privateKey = null): string
    {
        $encode = fn(array $value): string => rtrim(strtr(base64_encode((string)json_encode($value)), '+/', '-_'), '=');
        $now = time();

        $unsigned = $encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'key-1', ...$headers]) . '.' . $encode([
            'iss' => 'https://api.botframework.com',
            'aud' => 'app-id',
            'nbf' => $now - 10,
            'exp' => $now + 3600,
            'serviceUrl' => 'https://smba.trafficmanager.net/amer/',
            ...$claims,
        ]);

        openssl_sign($unsigned, $signature, $privateKey ?? static::signingKey()['private'], OPENSSL_ALGO_SHA256);

        return $unsigned . '.' . rtrim(strtr(base64_encode((string)$signature), '+/', '-_'), '=');
    }

    /**
     * Teams API JSON response.
     *
     * @param mixed $data Response data
     * @param int $status Response status
     * @return \Cake\Http\Client\Response
     */
    protected function teamsJson(mixed $data, int $status = 200): Response
    {
        return new Response(["HTTP/1.1 {$status} Response", 'Content-Type: application/json'], (string)json_encode($data));
    }

    /**
     * Fake the Bot Framework OpenID, Entra, and Connector endpoints.
     *
     * @param array<int, array{0: string, 1: string, 2: \Cake\Http\Client\Response}> $overrides Specific mocked responses
     * @return void
     */
    protected function teamsFake(array $overrides = []): void
    {
        foreach ($overrides as $override) {
            Client::addMockResponse($override[0], $override[1], $override[2]);
        }

        Client::addMockResponse('GET', 'https://login.botframework.com/v1/.well-known/openidconfiguration', $this->teamsJson(['jwks_uri' => 'https://login.botframework.com/v1/.well-known/keys']));
        Client::addMockResponse('GET', 'https://login.botframework.com/v1/.well-known/keys', $this->teamsJson(['keys' => $this->keys]));
        Client::addMockResponse('POST', 'https://login.microsoftonline.com/*', $this->teamsJson(['access_token' => 'bot-token', 'expires_in' => 3600]));
        Client::addMockResponse('POST', 'https://smba.trafficmanager.net/*', $this->teamsJson(['id' => 'reply-1']));
        Client::addMockResponse('PUT', 'https://smba.trafficmanager.net/*', $this->teamsJson(['id' => 'reply-1']));
        Client::addMockResponse('DELETE', 'https://smba.trafficmanager.net/*', $this->teamsJson([]));
    }

    /**
     * Re-fake the OpenID keys after rotation.
     *
     * @return void
     */
    protected function refreshKeysFake(): void
    {
        Client::clearMockResponses();
        $this->teamsFake();
    }

    /**
     * Captured Connector requests.
     *
     * @return array<int, \Psr\Http\Message\RequestInterface>
     */
    protected function connectorRequests(): array
    {
        return collection($this->history)
            ->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), 'smba.trafficmanager.net'))
            ->values()
            ->toList();
    }

    /**
     * Captured OpenID requests.
     *
     * @return array<int, \Psr\Http\Message\RequestInterface>
     */
    protected function openIdRequests(): array
    {
        return collection($this->history)
            ->filter(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), 'login.botframework.com'))
            ->values()
            ->toList();
    }

    /**
     * Message target for the channel thread.
     *
     * @param string $channel Channel id
     * @param string|null $threadId Thread id
     * @return \Crustum\AiInteraction\Transport\Contract\Target
     */
    protected function target(string $channel = '19:general@thread.tacv2', ?string $threadId = '1699999999999'): Target
    {
        return new Target($channel, $threadId);
    }
}
