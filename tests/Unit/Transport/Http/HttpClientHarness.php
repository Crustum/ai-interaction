<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Http;

use Cake\Http\Client;
use Crustum\AiInteraction\Transport\Http\HasHttpClientTrait;

/**
 * Harness exposing the trait helpers.
 */
class HttpClientHarness
{
    use HasHttpClientTrait;

    /**
     * Request timeout in seconds.
     *
     * @var int
     */
    public const int API_TIMEOUT = 30;

    /**
     * @param array<string, mixed> $options Client options
     */
    public function __construct(protected array $options = [], ?Client $http = null)
    {
        $this->http = $http;
    }

    /**
     * Exposed option helper.
     *
     * @param string $key Option key
     * @return string
     */
    public function exposedOption(string $key): string
    {
        return $this->option($key);
    }

    /**
     * Exposed HTTP client.
     *
     * @return \Cake\Http\Client
     */
    public function exposedHttp(): Client
    {
        return $this->http();
    }
}
