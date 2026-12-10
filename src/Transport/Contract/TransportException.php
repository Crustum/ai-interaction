<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Contract;

use Throwable;

/**
 * Transport failure marker.
 *
 * Implemented by every platform exception so hosts can catch transport
 * failures without naming each platform. Rate limits additionally
 * implement {@see \Crustum\AiInteraction\Transport\Contract\RateLimited}.
 */
interface TransportException extends Throwable
{
}
