<?php
declare(strict_types=1);

namespace Crustum\AiInteraction;

use Stringable;

/**
 * Portable rich-text content.
 *
 * Plain markdown source without platform escapes; each transport renders
 * it through its own format (Slack mrkdwn, Telegram HTML, GitHub GFM).
 * Kept non-final so host adapters can extend it for BC aliases.
 */
class Markdown implements Stringable
{
    /**
     * Create new markdown content.
     *
     * @param string $content Markdown content
     */
    public function __construct(protected string $content)
    {
    }

    /**
     * Create new markdown content.
     *
     * @param string $content Markdown content
     * @return static
     */
    public static function new(string $content): static
    {
        return new static($content);
    }

    /**
     * Markdown content.
     *
     * @return string
     */
    public function content(): string
    {
        return $this->content;
    }

    /**
     * Markdown content.
     *
     * @return string
     */
    public function __toString(): string
    {
        return $this->content;
    }
}
