<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\GitLab;

use Cake\Http\Client;
use Cake\Http\Client\Response;
use Closure;
use Crustum\AiInteraction\Test\Transport\TransportTestCase;
use Crustum\AiInteraction\Transport\Contract\Target;
use Crustum\AiInteraction\Transport\GitLab\GitLabClient;
use Crustum\AiInteraction\Transport\GitLab\GitLabWebhookParser;
use Psr\Http\Message\RequestInterface;

/**
 * GitLab transport test case.
 *
 * Owns the process cache reset plus the REST v4 fakes. Request history
 * and payload fixtures come from the shared TransportTestCase.
 */
abstract class GitLabTransportTestCase extends TransportTestCase
{
    /**
     * GitLab client under test.
     *
     * @var \Crustum\AiInteraction\Transport\GitLab\GitLabClient
     */
    protected GitLabClient $client;

    /**
     * Webhook parser under test.
     *
     * @var \Crustum\AiInteraction\Transport\GitLab\GitLabWebhookParser
     */
    protected GitLabWebhookParser $parser;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();
        GitLabClient::clearCache();
        $this->client = $this->newClient();
        $this->parser = new GitLabWebhookParser($this->client);
    }

    /**
     * GitLab client with the given option overrides.
     *
     * @param array<string, mixed> $options Client option overrides
     * @return \Crustum\AiInteraction\Transport\GitLab\GitLabClient
     */
    protected function newClient(array $options = []): GitLabClient
    {
        return new GitLabClient(array_merge([
            'connection' => 'GitLab',
            'apiUrl' => 'https://gitlab.example.com/api/v4',
            'token' => 'glpat-test',
            'cacheStore' => 'ai_interaction',
        ], $options));
    }

    /**
     * GitLab API response.
     *
     * @param mixed $data Response data
     * @param int $status Response status
     * @return \Cake\Http\Client\Response
     */
    protected function GitLabJson(mixed $data, int $status = 200): Response
    {
        return new Response(["HTTP/1.1 {$status} Response", 'Content-Type: application/json'], (string)json_encode($data));
    }

    /**
     * Fake a GitLab API response with an optional request matcher.
     *
     * @param string $method Request method
     * @param string $url URL pattern with optional trailing wildcard
     * @param \Cake\Http\Client\Response $response Mocked response
     * @param callable|null $match Request matcher
     * @return void
     */
    protected function GitLabMock(string $method, string $url, Response $response, ?callable $match = null): void
    {
        Client::addMockResponse($method, $url, $response, $match instanceof Closure ? ['match' => $match] : []);
    }

    /**
     * Fake the default GitLab API responses.
     *
     * @param array<int, array{0: string, 1: string, 2: \Cake\Http\Client\Response}> $overrides Specific mocked responses
     * @return void
     */
    protected function GitLabFake(array $overrides = []): void
    {
        foreach ($overrides as $override) {
            Client::addMockResponse($override[0], $override[1], $override[2]);
        }

        Client::addMockResponse('GET', 'https://gitlab.example.com/api/v4/user', $this->GitLabJson(['id' => 1, 'username' => 'demobot', 'name' => 'Demo Bot']));
        Client::addMockResponse('GET', 'https://gitlab.example.com/api/v4/projects/*', $this->GitLabJson(['id' => 1, 'path_with_namespace' => 'acme/site', 'name' => 'site']));
        Client::addMockResponse('GET', 'https://gitlab.example.com/api/v4/users*', $this->GitLabJson([['id' => 5, 'username' => 'acmejane', 'name' => 'Acme Jane']]));
    }

    /**
     * Captured platform requests without the bot identity noise.
     *
     * @return array<int, \Psr\Http\Message\RequestInterface>
     */
    protected function GitLabRequests(): array
    {
        return collection($this->history)
            ->reject(fn(RequestInterface $request): bool => (string)$request->getUri() === 'https://gitlab.example.com/api/v4/user')
            ->values()
            ->toList();
    }

    /**
     * Message target for the project thread.
     *
     * @param string $channel Project path
     * @param string|null $threadId Thread identifier
     * @return \Crustum\AiInteraction\Transport\Contract\Target
     */
    protected function target(string $channel = 'acme/site', ?string $threadId = 'issue:42'): Target
    {
        return new Target($channel, $threadId);
    }
}
