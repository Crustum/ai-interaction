<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Slack\Format;

use Crustum\AiInteraction\Transport\Format\BaseMarkdown;

/**
 * Agent markdown as Slack mrkdwn.
 *
 * Slack does not render markdown. It renders its own dialect, and the
 * differences are exactly the ones the model hits constantly: bold is a
 * single asterisk rather than two, a link is <url|label> rather than
 * [label](url), there are no headings, and a leading dash is not a bullet.
 * Sent raw, a finished turn reads with the asterisks intact. The fix is to
 * convert what the model already wrote, rather than asking it to write
 * something else.
 *
 * Every conversion requires a closing delimiter, which is what makes this
 * safe mid-stream: a message being edited as text arrives often ends inside
 * an unfinished `**`, and an unclosed marker simply stays literal until its
 * partner shows up.
 */
class Markdown extends BaseMarkdown
{
    /**
     * Convert agent markdown to Slack mrkdwn.
     *
     * Links run before bold, so a URL containing asterisks is not chewed up
     * by the bold pass.
     *
     * @param string $markdown The markdown produced by the agent.
     * @return string Text suitable for Slack's mrkdwn.
     */
    public function convert(string $markdown): string
    {
        $blocks = [];

        $text = self::extractFencedCode($markdown, $blocks, static fn(string $inner): string => static::wrapFenced($inner));
        $text = self::extractInlineCode($text, $blocks, static fn(string $inner): string => static::wrapInline($inner));
        $text = self::escape($text);
        $text = self::convertLinks($text);
        $text = self::convertBold($text);
        $text = self::renderHeadings($text);
        $text = self::renderBullets($text);

        return self::restoreBlocks($text, $blocks);
    }

    /**
     * Convert agent markdown to Slack mrkdwn.
     *
     * @param string $markdown The markdown produced by the agent.
     * @return string Text suitable for Slack's mrkdwn.
     */
    public static function toMrkdwn(string $markdown): string
    {
        return new static()->convert($markdown);
    }

    /**
     * Wrap fenced code as a Slack code block.
     *
     * @param string $inner Raw code inside the fence.
     * @return string Replacement block stored under a placeholder.
     */
    protected static function wrapFenced(string $inner): string
    {
        return "```\n" . self::escape(rtrim($inner)) . "\n```";
    }

    /**
     * Wrap an inline code span as Slack inline code.
     *
     * @param string $inner Raw code inside the backticks.
     * @return string Replacement block stored under a placeholder.
     */
    protected static function wrapInline(string $inner): string
    {
        return '`' . self::escape($inner) . '`';
    }

    /**
     * Render a markdown link in Slack's url|label form.
     *
     * @param string $label Link label.
     * @param string $url Link target.
     * @return string Replacement link text.
     */
    protected static function renderLink(string $label, string $url): string
    {
        return '<' . $url . '|' . $label . '>';
    }

    /**
     * Render double-asterisk bold as Slack single-asterisk bold.
     *
     * @param string $inner Text inside the markers.
     * @return string Replacement bold text.
     */
    protected static function renderBold(string $inner): string
    {
        return '*' . $inner . '*';
    }

    /**
     * Slack's text back into plain text, for the agent.
     *
     * A message arrives with & < > escaped, users as <@U…>, and links wrapped
     * as <url|label>. None of that is what the person typed, and none of it
     * belongs in a coding task.
     *
     * @param string $text Raw Slack message text.
     * @return string Plain text suitable for the agent.
     */
    public function parse(string $text): string
    {
        $text = (string)preg_replace('/<(https?:\/\/[^>|]+)(?:\|[^>]*)?>/', '$1', $text);
        $text = (string)preg_replace('/<[@#!][^>]*>/', '', $text);

        return trim(self::decodeEntities($text));
    }

    /**
     * Slack's text back into plain text, for the agent.
     *
     * @param string $text Raw Slack message text.
     * @return string Plain text suitable for the agent.
     */
    public static function fromMrkdwn(string $text): string
    {
        return new static()->parse($text);
    }
}
