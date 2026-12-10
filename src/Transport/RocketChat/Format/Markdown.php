<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\RocketChat\Format;

use Crustum\AiInteraction\Transport\Format\BaseMarkdown;

/**
 * Agent markdown as Rocket.Chat text.
 *
 * Rocket.Chat renders a markdown subset close to what the model already
 * writes: double-asterisk bold, inline code, fenced code, and [label](url)
 * links all survive the trip. The fix is the one the terminal renderer uses:
 * convert what the model already wrote, rather than asking it to write
 * something else — which here means mostly passing text through, with
 * headings dropped to bold, list markers widened to bullets, and pipe
 * tables wrapped into aligned code blocks Rocket.Chat cannot render.
 *
 * Plain text needs no &<> escaping on the way out; the shared escape exists
 * for the contract only. Every conversion requires a closing delimiter, which
 * is what makes this safe mid-stream: a message being edited as text arrives
 * will often end inside an unfinished `**`, and an unclosed marker simply
 * stays literal until its partner shows up.
 */
class Markdown extends BaseMarkdown
{
    /**
     * Convert agent markdown to Rocket.Chat text.
     *
     * @param string $markdown The markdown produced by the agent.
     * @return string Text suitable for Rocket.Chat.
     */
    public function convert(string $markdown): string
    {
        $blocks = [];

        $text = self::extractFencedCode($markdown, $blocks, static fn(string $inner): string => static::wrapFenced($inner));
        $text = self::extractInlineCode($text, $blocks, static fn(string $inner): string => static::wrapInline($inner));
        $text = self::renderTables($text);
        $text = self::renderHeadings($text);
        $text = self::renderBullets($text);

        return self::restoreBlocks($text, $blocks);
    }

    /**
     * Convert agent markdown to Rocket.Chat text.
     *
     * @param string $markdown The markdown produced by the agent.
     * @return string Text suitable for Rocket.Chat.
     */
    public static function toRocketChat(string $markdown): string
    {
        return new static()->convert($markdown);
    }

    /**
     * Rocket.Chat text back into plain text, for the agent.
     *
     * A message arrives with & < > escaped and mentions wrapped as <@uid>.
     * None of that is what the person typed, and none of it belongs in a
     * coding task.
     *
     * @param string $text Raw Rocket.Chat message text.
     * @return string Plain text suitable for the agent.
     */
    public function parse(string $text): string
    {
        $text = (string)preg_replace('/<@[^\s>]+>/', '', $text);

        return trim(self::decodeEntities($text));
    }

    /**
     * Rocket.Chat text back into plain text, for the agent.
     *
     * @param string $text Raw Rocket.Chat message text.
     * @return string Plain text suitable for the agent.
     */
    public static function fromRocketChat(string $text): string
    {
        return new static()->parse($text);
    }

    /**
     * Aligned code block for a portable table.
     *
     * Builds pipe rows from headers and rows, then reuses the table fence
     * logic so cards and markdown share one alignment implementation.
     *
     * @param array<int, string> $headers Table headers.
     * @param array<int, array<int, string>> $rows Table rows.
     * @return string Fenced, column-aligned block.
     */
    public static function tableToCodeBlock(array $headers, array $rows): string
    {
        $pipe = static fn(array $cells): string => '| ' . implode(' | ', $cells) . ' |';

        $block = [$pipe($headers), '|' . str_repeat('---|', count($headers))];

        foreach ($rows as $row) {
            $block[] = $pipe(array_values($row));
        }

        return implode("\n", self::alignTable($block));
    }

    /**
     * Wrap fenced code as a Rocket.Chat code block.
     *
     * @param string $inner Raw code inside the fence.
     * @return string Replacement block stored under a placeholder.
     */
    protected static function wrapFenced(string $inner): string
    {
        return "```\n" . rtrim($inner) . "\n```";
    }

    /**
     * Wrap an inline code span as Rocket.Chat inline code.
     *
     * @param string $inner Raw code inside the backticks.
     * @return string Replacement block stored under a placeholder.
     */
    protected static function wrapInline(string $inner): string
    {
        return '`' . $inner . '`';
    }

    /**
     * Render pipe tables as aligned code blocks.
     *
     * Rocket.Chat does not render tables, so a table would arrive as raw
     * pipes. A fenced block with padded columns reads the same everywhere.
     * Only header-plus-delimiter blocks are touched, which keeps this safe
     * mid-stream: a partial table stays literal until its delimiter arrives,
     * and re-running over an already-fenced table changes nothing.
     *
     * @param string $text Text with fenced and inline code already extracted.
     * @return string Text with tables replaced by code blocks.
     */
    protected static function renderTables(string $text): string
    {
        $lines = explode("\n", $text);
        $out = [];
        $count = count($lines);
        $i = 0;

        while ($i < $count) {
            if (
                self::isTableRow($lines[$i])
                && $i + 1 < $count
                && self::isDelimiterRow($lines[$i + 1])
            ) {
                $block = [$lines[$i], $lines[$i + 1]];
                $i += 2;

                while ($i < $count && self::isTableRow($lines[$i])) {
                    $block[] = $lines[$i];
                    $i++;
                }

                if ($out !== [] && trim(end($out)) !== '') {
                    $out[] = '';
                }

                foreach (self::alignTable($block) as $row) {
                    $out[] = $row;
                }

                if ($i < $count && trim($lines[$i]) !== '') {
                    $out[] = '';
                }

                continue;
            }

            $out[] = $lines[$i];
            $i++;
        }

        return implode("\n", $out);
    }

    /**
     * Whether a line opens or continues a pipe table.
     *
     * @param string $line Single text line.
     * @return bool Whether the line starts a table row.
     */
    protected static function isTableRow(string $line): bool
    {
        return (bool)preg_match('/^\s*\|/', $line);
    }

    /**
     * Whether a line separates a table header from its body.
     *
     * @param string $line Single text line.
     * @return bool Whether every cell is dashes with optional alignment colons.
     */
    protected static function isDelimiterRow(string $line): bool
    {
        $cells = self::splitCells($line);

        if ($cells === []) {
            return false;
        }

        return array_all($cells, fn(string $cell): bool => preg_match('/^:?-+:?$/', $cell) === 1);
    }

    /**
     * Split a table row into trimmed cells.
     *
     * @param string $line Single table row.
     * @return list<string> Cell contents without the outer pipes.
     */
    protected static function splitCells(string $line): array
    {
        $trimmed = trim($line);

        if (!str_starts_with($trimmed, '|')) {
            return [];
        }

        $cells = explode('|', trim($trimmed, '|'));

        return array_map(trim(...), $cells);
    }

    /**
     * Align a table block and wrap it in a code fence.
     *
     * @param list<string> $block Header, delimiter and body rows.
     * @return list<string> Fenced, column-aligned rows.
     */
    protected static function alignTable(array $block): array
    {
        $rows = array_map(self::splitCells(...), $block);
        $columns = 0;

        foreach ($rows as $cells) {
            $columns = max($columns, count($cells));
        }

        $widths = [];

        for ($position = 0; $position < $columns; $position++) {
            $width = 3;

            foreach ($rows as $index => $cells) {
                if ($index === 1) {
                    continue;
                }

                $width = max($width, mb_strlen($cells[$position] ?? ''));
            }

            $widths[] = $width;
        }

        $aligned = ['```'];

        foreach ($rows as $index => $cells) {
            $cells = array_pad($cells, $columns, '');

            if ($index === 1) {
                $aligned[] = self::alignDelimiter($block[1], $widths);
            } else {
                $parts = [];

                foreach ($cells as $position => $cell) {
                    $parts[] = ' ' . mb_str_pad($cell, $widths[$position]) . ' ';
                }

                $aligned[] = '|' . implode('|', $parts) . '|';
            }
        }

        $aligned[] = '```';

        return $aligned;
    }

    /**
     * Rebuild a delimiter row to the measured column widths.
     *
     * @param string $line Original delimiter row, carrying the alignment colons.
     * @param list<int> $widths Measured content width per column.
     * @return string Normalized delimiter row.
     */
    protected static function alignDelimiter(string $line, array $widths): string
    {
        $cells = array_pad(self::splitCells($line), count($widths), '');
        $parts = [];

        foreach ($cells as $position => $cell) {
            $left = str_starts_with($cell, ':');
            $right = str_ends_with($cell, ':');
            $dashes = str_repeat('-', max($widths[$position], 1));
            $parts[] = ' ' . ($left ? ':' : '') . $dashes . ($right ? ':' : '') . ' ';
        }

        return '|' . implode('|', $parts) . '|';
    }
}
