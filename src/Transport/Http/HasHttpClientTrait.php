<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Http;

use Cake\Event\EventManager;
use Cake\Http\Client;

/**
 * Shared platform HTTP mechanics.
 *
 * Assumes `protected array $options` and `API_TIMEOUT` on the user.
 */
trait HasHttpClientTrait
{
    /**
     * Platform HTTP client.
     *
     * @var \Cake\Http\Client|null
     */
    protected ?Client $http = null;

    /**
     * Client option.
     *
     * @param string $key Option key
     * @return string
     */
    protected function option(string $key): string
    {
        return (string)($this->options[$key] ?? '');
    }

    /**
     * Platform HTTP client.
     *
     * @return \Cake\Http\Client
     */
    protected function http(): Client
    {
        if (!$this->http instanceof Client) {
            $this->http = new Client(['timeout' => static::API_TIMEOUT]);
            $this->http->setEventManager(EventManager::instance());
        }

        return $this->http;
    }
}
