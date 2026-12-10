<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Github;

use Cake\Http\Client;
use Cake\Http\Client\Response;
use Closure;
use Crustum\AiInteraction\Test\Transport\TransportTestCase;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\Github\GithubClient;
use Crustum\AiInteraction\Transport\Github\GithubWebhookParser;
use Psr\Http\Message\RequestInterface;

/**
 * GitHub transport test case.
 *
 * Owns the process cache reset plus the GitHub App fakes. Request history
 * and payload fixtures come from the shared TransportTestCase.
 */
abstract class GithubTransportTestCase extends TransportTestCase
{
    /**
     * GitHub client under test.
     *
     * @var \Crustum\AiInteraction\Transport\Github\GithubClient
     */
    protected GithubClient $client;

    /**
     * Webhook parser under test.
     *
     * @var \Crustum\AiInteraction\Transport\Github\GithubWebhookParser
     */
    protected GithubWebhookParser $parser;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        GithubClient::clearCache();
        $this->client = $this->newClient();
        $this->parser = new GithubWebhookParser($this->client);
    }

    /**
     * GitHub client with the given option overrides.
     *
     * @param array<string, mixed> $options Client option overrides
     * @return \Crustum\AiInteraction\Transport\Github\GithubClient
     */
    protected function newClient(array $options = []): GithubClient
    {
        return new GithubClient(array_merge([
            'connection' => 'github',
            'appId' => '12345',
            'privateKey' => static::testPrivateKey(),
            'cacheStore' => 'ai_interaction',
        ], $options));
    }

    /**
     * RSA private key for signing GitHub App tokens in tests.
     *
     * @return string
     */
    protected static function testPrivateKey(): string
    {
        static $key = null;

        if ($key === null) {
            openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $key);
        }

        return $key;
    }

    /**
     * Public key matching the test private key.
     *
     * @return string
     */
    protected static function testPublicKey(): string
    {
        return (string)openssl_pkey_get_details(openssl_pkey_get_private(static::testPrivateKey()))['key'];
    }

    /**
     * Decoded JWT claims when the request signature verifies.
     *
     * @param \Psr\Http\Message\RequestInterface $request Captured request
     * @return array<string, mixed>|null
     */
    protected function jwtClaims(RequestInterface $request): ?array
    {
        $parts = explode('.', str_replace('Bearer ', '', $request->getHeaderLine('Authorization')));

        if (count($parts) !== 3) {
            return null;
        }

        [$header, $claims, $signature] = $parts;
        $decode = fn(string $value): string => base64_decode(strtr($value, '-_', '+/'));

        /** @var array<string, mixed>|null $decoded */
        $decoded = openssl_verify($header . '.' . $claims, $decode($signature), static::testPublicKey(), OPENSSL_ALGO_SHA256) === 1
            ? json_decode($decode($claims), true)
            : null;

        return $decoded;
    }

    /**
     * GitHub API response.
     *
     * @param mixed $data Response data
     * @param int $status Response status
     * @return \Cake\Http\Client\Response
     */
    protected function githubJson(mixed $data, int $status = 200): Response
    {
        return new Response(["HTTP/1.1 {$status} Response", 'Content-Type: application/json'], (string)json_encode($data));
    }

    /**
     * Fake a GitHub API response with an optional request matcher.
     *
     * @param string $method Request method
     * @param string $url URL pattern with optional trailing wildcard
     * @param \Cake\Http\Client\Response $response Mocked response
     * @param ?\Closure $match Request matcher
     * @return void
     */
    protected function githubMock(string $method, string $url, Response $response, ?Closure $match = null): void
    {
        Client::addMockResponse($method, $url, $response, $match instanceof Closure ? ['match' => $match] : []);
    }

    /**
     * Fake the default GitHub App responses.
     *
     * Specific mocks register first so they win over the generic fallbacks.
     *
     * @param array<int, array{0: string, 1: string, 2: \Cake\Http\Client\Response, 3?: ?\Closure}> $overrides Specific mocked responses
     * @return void
     */
    protected function githubFake(array $overrides = []): void
    {
        foreach ($overrides as $override) {
            $this->githubMock($override[0], $override[1], $override[2], $override[3] ?? null);
        }

        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/app/installations?per_page=1', $this->githubJson([['id' => 678]]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/*', $this->githubJson(['token' => 'ghs_test']));
        $this->githubMock('GET', 'https://api.github.com/*', $this->githubJson(['id' => 678]), fn(RequestInterface $request): bool => str_ends_with((string)$request->getUri(), '/installation'));
    }

    /**
     * Captured platform requests without the app and installation noise.
     *
     * @return array<int, \Psr\Http\Message\RequestInterface>
     */
    protected function githubRequests(): array
    {
        return collection($this->history)
            ->reject(fn(RequestInterface $request): bool => str_contains((string)$request->getUri(), 'api.github.com/app')
                || str_ends_with((string)$request->getUri(), '/installation')
                || str_contains((string)$request->getUri(), '/access_tokens'))
            ->values()
            ->toList();
    }

    /**
     * Bodies of the installation token requests in the captured history.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function tokenMints(): array
    {
        return collection($this->history)
            ->filter(fn(RequestInterface $request): bool => str_ends_with((string)$request->getUri(), '/access_tokens'))
            ->map(fn(RequestInterface $request): array => $this->httpJsonBody($request))
            ->values()
            ->toList();
    }

    /**
     * Message target for the repository thread.
     *
     * @param string $channel Repository full name
     * @param ?string $threadId Thread identifier
     * @return \Crustum\AiInteraction\Transport\Contract\Target
     */
    protected function target(string $channel = 'acme/site', ?string $threadId = '42'): Target
    {
        return new Target($channel, $threadId);
    }

    /**
     * Fake two installations sharing the repository name.
     *
     * @return void
     */
    protected function installationFakes(): void
    {
        $this->githubMock('GET', 'https://api.github.com/app', $this->githubJson(['slug' => 'demobot']));
        $this->githubMock('GET', 'https://api.github.com/repos/acme/site/installation', $this->githubJson(['id' => 111]));
        $this->githubMock('GET', 'https://api.github.com/repos/beta/site/installation', $this->githubJson(['id' => 222]));
        $this->githubMock('POST', 'https://api.github.com/app/installations/111/access_tokens', $this->githubJson(['token' => 'ghs_acme']));
        $this->githubMock('POST', 'https://api.github.com/app/installations/222/access_tokens', $this->githubJson(['token' => 'ghs_beta']));
        $this->githubMock('GET', 'https://api.github.com/repos/*', $this->githubJson(['id' => 9001]));
        $this->githubMock('POST', 'https://api.github.com/repos/*', $this->githubJson(['id' => 9001]));
    }

    /**
     * Webhook delivery naming the repository and installation.
     *
     * @param string $repository Repository full name
     * @param int $installation Installation id
     * @param array<string, mixed> $overrides Payload overrides
     * @return array<string, mixed>
     */
    protected function installationDelivery(string $repository, int $installation, array $overrides = []): array
    {
        return [
            ...$this->transportPayload('github/issue_comment'),
            'repository' => ['full_name' => $repository],
            'installation' => ['id' => $installation],
            ...$overrides,
        ];
    }

    /**
     * Count of minted installation tokens in the captured requests.
     *
     * @return int
     */
    protected function installationMints(): int
    {
        return collection($this->history)
            ->filter(fn(RequestInterface $request): bool => str_ends_with((string)$request->getUri(), '/access_tokens'))
            ->count();
    }
}
