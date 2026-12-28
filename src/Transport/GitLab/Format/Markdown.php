<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\GitLab\Format;

use Crustum\AiInteraction\Transport\Git\Format\GitNotesMarkdown;

/**
 * GitLab markdown card renderer.
 *
 * Buttons and selects degrade to text because notes have no interactive
 * widgets. Raw cards may carry a verbatim body under raw['gitlab']['body'].
 * GitLab handles mentions natively, so `@` stays untouched.
 */
class Markdown extends GitNotesMarkdown
{
    /**
     * Raw payload key for a verbatim body.
     *
     * @var string
     */
    protected const string RAW_KEY = 'gitlab';

    /**
     * Maximum body bytes (1 MiB note limit).
     *
     * @var int
     */
    protected const int MAX_BYTES = 1048576;

    /**
     * Platform label for limit errors.
     *
     * @var string
     */
    protected const string PLATFORM_LABEL = 'GitLab';
}
