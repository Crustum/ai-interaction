<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Telegram\Format;

use Closure;
use Crustum\AiInteraction\Transport\Format\PlaceholderTokens;

/**
 * Telegram MarkdownV2 renderer.
 *
 * Ported from AiDialog Telegram MarkdownRenderer: escapes the MarkdownV2
 * reserved characters everywhere except inside code spans and link targets,
 * so one missed underscore cannot reject the whole message.
 */
class MarkdownV2
{
    /**
     * Code block pattern.
     *
     * @var string
     */
    protected const string CODE_BLOCK = '/```([^\n`]*)\n(.*?)```/s';

    /**
     * Code pattern.
     *
     * @var string
     */
    protected const string CODE = '/`([^`\n]+)`/';

    /**
     * Link pattern.
     *
     * @var string
     */
    protected const string LINK = '/\[([^\]]+)]\(([^)]+)\)/';

    /**
     * Asterisk italic pattern.
     *
     * @var string
     */
    protected const string ASTERISK_ITALIC = '/(?<!\*)\*([^*\n]+)\*(?!\*)/';

    /**
     * Underscore italic pattern.
     *
     * @var string
     */
    protected const string UNDERSCORE_ITALIC = '/(?<!\w)_([^_\n]+)_(?!\w)/';

    /**
     * Reserved pattern.
     *
     * @var string
     */
    protected const string RESERVED = '/([_*\[\]()~`>#+\-=|{}.!\\\\])/';

    /**
     * Render the markdown.
     *
     * @param string $markdown Markdown source
     * @return string
     */
    public static function render(string $markdown): string
    {
        return static::inline(PlaceholderTokens::strip($markdown));
    }

    /**
     * Inline markdown.
     *
     * @param string $markdown Markdown source
     * @return string
     */
    protected static function inline(string $markdown): string
    {
        return PlaceholderTokens::protect($markdown, [
            static::CODE_BLOCK => fn(array $match): string => '```' . $match[1] . "\n" . static::escapeCode($match[2]) . '```',
            static::CODE => fn(array $match): string => '`' . static::escapeCode($match[1]) . '`',
            static::LINK => fn(array $match): string => '[' . static::inline($match[1]) . '](' . static::escapeUrl($match[2]) . ')',
            PlaceholderTokens::BOLD => static::wrap('*'),
            PlaceholderTokens::STRIKE => static::wrap('~'),
            static::ASTERISK_ITALIC => static::wrap('_'),
            static::UNDERSCORE_ITALIC => static::wrap('_'),
        ], static::escape(...));
    }

    /**
     * Wrap callback.
     *
     * @param string $marker Wrap marker
     * @return \Closure(array<int|string, string>): string
     */
    protected static function wrap(string $marker): Closure
    {
        return fn(array $match): string => $marker . static::inline($match[1]) . $marker;
    }

    /**
     * Escape the text.
     *
     * @param string $text Plain text
     * @return string
     */
    protected static function escape(string $text): string
    {
        return preg_replace(static::RESERVED, '\\\\$1', $text) ?? $text;
    }

    /**
     * Escape the code.
     *
     * @param string $text Code text
     * @return string
     */
    protected static function escapeCode(string $text): string
    {
        return preg_replace('/([`\\\\])/', '\\\\$1', $text) ?? $text;
    }

    /**
     * Escape the URL.
     *
     * @param string $url Link URL
     * @return string
     */
    protected static function escapeUrl(string $url): string
    {
        return preg_replace('/([)\\\\])/', '\\\\$1', $url) ?? $url;
    }
}
