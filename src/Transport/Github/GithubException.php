<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Github;

use Crustum\AiInteraction\Transport\Contract\TransportException;
use RuntimeException;

/**
 * GitHub transport failure.
 */
class GithubException extends RuntimeException implements TransportException
{
}
