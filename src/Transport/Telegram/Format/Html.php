<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Telegram\Format;

use Crustum\AiInteraction\Transport\Format\BaseMarkdown;

/**
 * The agent's markdown, as Telegram HTML.
 *
 * Ported from Panifex Telegram Markdown. HTML rather than MarkdownV2, for
 * two reasons. MarkdownV2 reserves more than a dozen characters that must be
 * escaped everywhere — in prose, in file paths, in code — and one missed
 * underscore rejects the whole message. And its bold is a single asterisk,
 * so the model's `**bold**` would not render even after all that. HTML needs
 * three characters escaped and nothing else.
 *
 * Every conversion requires a closing delimiter, which is what makes this
 * safe mid-stream: a message being edited as text arrives will often end
 * inside an unfinished `**`, and an unclosed marker simply stays literal
 * until its partner shows up.
 */
class Html extends BaseMarkdown
{
    /**
     * Convert agent markdown to Telegram-safe HTML.
     *
     * Bold runs before links, so a URL containing asterisks is not chewed up
     * by the bold pass.
     *
     * @param string $markdown The markdown produced by the agent.
     * @return string HTML suitable for Telegram's parse_mode=HTML.
     */
    public function convert(string $markdown): string
    {
        $blocks = [];

        $text = self::extractFencedCode($markdown, $blocks, static fn(string $inner): string => static::wrapFenced($inner));
        $text = self::extractInlineCode($text, $blocks, static fn(string $inner): string => static::wrapInline($inner));
        $text = self::escape($text);
        $text = self::convertBold($text);
        $text = self::convertLinks($text);

        return self::restoreBlocks($text, $blocks);
    }

    /**
     * Convert agent markdown to Telegram-safe HTML.
     *
     * @param string $markdown The markdown produced by the agent.
     * @return string HTML suitable for Telegram's parse_mode=HTML.
     */
    public static function toTelegramHtml(string $markdown): string
    {
        return new static()->convert($markdown);
    }

    /**
     * Wrap fenced code as a preformatted HTML block.
     *
     * @param string $inner Raw code inside the fence.
     * @return string Replacement block stored under a placeholder.
     */
    protected static function wrapFenced(string $inner): string
    {
        return '<pre><code>' . self::escape(rtrim($inner)) . '</code></pre>';
    }

    /**
     * Wrap an inline code span as an HTML code element.
     *
     * @param string $inner Raw code inside the backticks.
     * @return string Replacement block stored under a placeholder.
     */
    protected static function wrapInline(string $inner): string
    {
        return '<code>' . self::escape($inner) . '</code>';
    }

    /**
     * Render a markdown link as an HTML anchor.
     *
     * @param string $label Link label.
     * @param string $url Link target.
     * @return string Replacement link text.
     */
    protected static function renderLink(string $label, string $url): string
    {
        return '<a href="' . $url . '">' . $label . '</a>';
    }

    /**
     * Render double-asterisk bold as an HTML bold element.
     *
     * @param string $inner Text inside the markers.
     * @return string Replacement bold text.
     */
    protected static function renderBold(string $inner): string
    {
        return '<b>' . $inner . '</b>';
    }
}
