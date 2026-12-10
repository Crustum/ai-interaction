<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Test\Unit\Transport\Git;

use Crustum\AiInteraction\Transport\Contract\TransportException;
use RuntimeException;

/**
 * Transport failure stub.
 */
class StubTransportException extends RuntimeException implements TransportException
{
}
