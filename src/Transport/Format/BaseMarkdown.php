<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Format;

/**
 * Shared agent-markdown pipeline for chat transports.
 *
 * Every dialect runs the same shape: guard fenced code first so nothing
 * inside it is treated as markup, then inline code, then the dialect's own
 * replacements, then restore the guarded blocks.
 */
abstract class BaseMarkdown
{
    /**
     * Escape the three characters that would otherwise break chat markup.
     *
     * @param string $text Raw text to escape.
     * @return string Escaped text.
     */
    final public static function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * Convert agent markdown to this dialect.
     *
     * @param string $markdown The markdown produced by the agent.
     * @return string Dialect-ready text.
     */
    abstract public function convert(string $markdown): string;

    /**
     * Convert this dialect's text back into plain text, for the agent.
     *
     * @param string $text Raw dialect message text.
     * @return string Plain text suitable for the agent.
     */
    public function parse(string $text): string
    {
        return $text;
    }

    /**
     * Wrap a fenced code block for this dialect.
     *
     * @param string $inner Raw code inside the fence.
     * @return string Replacement block stored under a placeholder.
     */
    abstract protected static function wrapFenced(string $inner): string;

    /**
     * Wrap an inline code span for this dialect.
     *
     * @param string $inner Raw code inside the backticks.
     * @return string Replacement block stored under a placeholder.
     */
    abstract protected static function wrapInline(string $inner): string;

    /**
     * Render a markdown link for this dialect.
     *
     * @param string $label Link label.
     * @param string $url Link target.
     * @return string Replacement link text.
     */
    protected static function renderLink(string $label, string $url): string
    {
        return '[' . $label . '](' . $url . ')';
    }

    /**
     * Render double-asterisk bold for this dialect.
     *
     * @param string $inner Text inside the markers.
     * @return string Replacement bold text.
     */
    protected static function renderBold(string $inner): string
    {
        return '**' . $inner . '**';
    }

    /**
     * Replace fenced code blocks first, leaving a placeholder to restore later.
     *
     * @param string $markdown Markdown possibly containing fenced code blocks.
     * @param list<string> $blocks Accumulator receiving the replacement blocks.
     * @param callable(string): string $wrap Wrapper turning raw inner code into a block.
     * @return string Text with fenced code blocks replaced by placeholders.
     */
    final protected static function extractFencedCode(string $markdown, array &$blocks, callable $wrap): string
    {
        return (string)preg_replace_callback(
            '/```[a-zA-Z0-9_+-]*\n(.*?)```/s',
            static function (array $match) use (&$blocks, $wrap): string {
                $blocks[] = $wrap($match[1]);

                return "\0block" . (count($blocks) - 1) . "\0";
            },
            $markdown,
        );
    }

    /**
     * Replace inline code spans, leaving a placeholder to restore later.
     *
     * @param string $text Text possibly containing inline code spans.
     * @param list<string> $blocks Accumulator receiving the replacement blocks.
     * @param callable(string): string $wrap Wrapper turning raw inner code into a block.
     * @return string Text with inline code spans replaced by placeholders.
     */
    final protected static function extractInlineCode(string $text, array &$blocks, callable $wrap): string
    {
        return (string)preg_replace_callback(
            '/`([^`\n]+)`/',
            static function (array $match) use (&$blocks, $wrap): string {
                $blocks[] = $wrap($match[1]);

                return "\0block" . (count($blocks) - 1) . "\0";
            },
            $text,
        );
    }

    /**
     * Turn markdown links into the dialect's link form.
     *
     * @param string $text Escaped text possibly containing markdown links.
     * @return string Text with markdown links replaced.
     */
    final protected static function convertLinks(string $text): string
    {
        return (string)preg_replace_callback(
            '/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/',
            static fn(array $match): string => static::renderLink($match[1], $match[2]),
            $text,
        );
    }

    /**
     * Convert double-asterisk bold into the dialect's bold form.
     *
     * @param string $text Escaped text possibly containing bold markers.
     * @return string Text with bold markers replaced.
     */
    final protected static function convertBold(string $text): string
    {
        return (string)preg_replace_callback(
            '/\*\*(?=\S)(.+?)(?<=\S)\*\*/s',
            static fn(array $match): string => static::renderBold($match[1]),
            $text,
        );
    }

    /**
     * Render headings as bold: chats without headings show the nearest thing.
     *
     * @param string $text Escaped text possibly containing markdown headings.
     * @return string Text with headings replaced by bold lines.
     */
    final protected static function renderHeadings(string $text): string
    {
        return (string)preg_replace('/^#{1,6}[ \t]+(.+?)[ \t]*#*$/m', '*$1*', $text);
    }

    /**
     * Render list markers as bullets.
     *
     * @param string $text Escaped text possibly containing list items.
     * @return string Text with list markers replaced by bullets.
     */
    final protected static function renderBullets(string $text): string
    {
        return (string)preg_replace('/^([ \t]*)[-*][ \t]+/m', '$1• ', $text);
    }

    /**
     * Put the guarded code blocks back where their placeholders were.
     *
     * @param string $text Text containing placeholders left by the extract helpers.
     * @param list<string> $blocks Replacement blocks in extraction order.
     * @return string Text with every placeholder replaced by its block.
     */
    final protected static function restoreBlocks(string $text, array $blocks): string
    {
        foreach ($blocks as $index => $block) {
            $text = str_replace("\0block{$index}\0", $block, $text);
        }

        return $text;
    }

    /**
     * Decode the three entities chats escape on the way in.
     *
     * @param string $text Inbound chat text with entities.
     * @return string Text with entities decoded.
     */
    final protected static function decodeEntities(string $text): string
    {
        return str_replace(['&lt;', '&gt;', '&amp;'], ['<', '>', '&'], $text);
    }
}
