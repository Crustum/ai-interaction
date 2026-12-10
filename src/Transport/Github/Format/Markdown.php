<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Github\Format;

use Crustum\AiInteraction\Transport\Git\Format\GitNotesMarkdown;

/**
 * GitHub markdown card renderer.
 *
 * Buttons and selects degrade to text because issues have no interactive
 * widgets. Raw cards may carry a verbatim body under raw['github']['body'].
 */
class Markdown extends GitNotesMarkdown
{
    /**
     * Raw payload key for a verbatim body.
     *
     * @var string
     */
    protected const string RAW_KEY = 'github';

    /**
     * Maximum body bytes.
     *
     * @var int
     */
    protected const int MAX_BYTES = 262144;

    /**
     * Platform label for limit errors.
     *
     * @var string
     */
    protected const string PLATFORM_LABEL = 'GitHub';

    /**
     * Escape replacements for plain text.
     *
     * GitHub breaks mentions, so `@` stays escaped.
     *
     * @return array<string, string>
     */
    protected static function escapeMap(): array
    {
        return ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '@' => '@&#8203;'];
    }
}
