<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Teams;

use Crustum\AiInteraction\Transport\Contract\TransportException;
use RuntimeException;

/**
 * Teams transport failure.
 */
class TeamsException extends RuntimeException implements TransportException
{
}
