<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Http;

use Cake\Http\Client;
use Crustum\AiInteraction\Test\Transport\TransportTestCase;

/**
 * Shared HTTP client mechanics coverage.
 */
final class HasHttpClientTest extends TransportTestCase
{
    public function testReadsOptionsAndBuildsALazyClient(): void
    {
        $client = new HttpClientHarness(['base' => 'https://example.com', 'missing' => '']);

        self::assertSame('https://example.com', $client->exposedOption('base'));
        self::assertSame('', $client->exposedOption('nope'));
        self::assertInstanceOf(Client::class, $client->exposedHttp());
        self::assertSame($client->exposedHttp(), $client->exposedHttp());
    }

    public function testKeepsAnInjectedClient(): void
    {
        $http = new Client();
        $client = new HttpClientHarness([], $http);

        self::assertSame($http, $client->exposedHttp());
    }
}
