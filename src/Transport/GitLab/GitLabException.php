<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\GitLab;

use Crustum\AiInteraction\Transport\Contract\TransportException;
use RuntimeException;

/**
 * GitLab transport failure.
 */
class GitLabException extends RuntimeException implements TransportException
{
}
