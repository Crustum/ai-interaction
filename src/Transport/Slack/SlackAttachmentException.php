<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Slack;

/**
 * Slack attachment failure.
 *
 * Thrown when a file cannot be fetched from Slack (untrusted host, the
 * sign-in page Slack answers without the files scope, a redirect the
 * token cannot follow) or uploaded to it.
 */
class SlackAttachmentException extends SlackException
{
}
