<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Teams\Format;

use Crustum\AiInteraction\Transport\Format\BaseMarkdown;

/**
 * Agent markdown as Teams text.
 *
 * Teams renders markdown for `textFormat: markdown` activities and plain
 * text for `textFormat: plain`. Mentions arrive as `<at>name</at>` blocks
 * with a parallel `entities` list; the parser strips the bot mention and
 * unwraps the rest to `@name`.
 */
class Markdown extends BaseMarkdown
{
    /**
     * Convert agent markdown to Teams markdown.
     *
     * @param string $markdown Agent markdown
     * @return string Text suitable for Teams
     */
    public function convert(string $markdown): string
    {
        $blocks = [];

        $text = self::extractFencedCode($markdown, $blocks, static fn(string $inner): string => static::wrapFenced($inner));
        $text = self::extractInlineCode($text, $blocks, static fn(string $inner): string => static::wrapInline($inner));
        $text = self::renderHeadings($text);
        $text = self::renderBullets($text);

        return self::restoreBlocks($text, $blocks);
    }

    /**
     * Convert agent markdown to Teams markdown.
     *
     * @param string $markdown Agent markdown
     * @return string Text suitable for Teams
     */
    public static function toTeams(string $markdown): string
    {
        return new static()->convert($markdown);
    }

    /**
     * Teams text back into plain text, for the agent.
     *
     * @param string $text Raw Teams message text
     * @return string Plain text suitable for the agent
     */
    public function parse(string $text): string
    {
        return trim(self::decodeEntities((string)preg_replace('/<at>(.*?)<\/at>/s', '@$1', $text)));
    }

    /**
     * Teams text back into plain text, for the agent.
     *
     * @param string $text Raw Teams message text
     * @return string Plain text suitable for the agent
     */
    public static function fromTeams(string $text): string
    {
        return new static()->parse($text);
    }

    /**
     * Wrap fenced code as a Teams code block.
     *
     * @param string $inner Raw code inside the fence
     * @return string Replacement block stored under a placeholder
     */
    protected static function wrapFenced(string $inner): string
    {
        return "```\n" . rtrim($inner) . "\n```";
    }

    /**
     * Wrap an inline code span as Teams inline code.
     *
     * @param string $inner Raw code inside the backticks
     * @return string Replacement block stored under a placeholder
     */
    protected static function wrapInline(string $inner): string
    {
        return '`' . $inner . '`';
    }
}
