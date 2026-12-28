<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\Transport\Format;

use Cake\Utility\Security;
use Closure;

/**
 * Placeholder tokens for message rendering.
 *
 * Protects code fences and inline code while the surrounding text is transformed.
 */
class PlaceholderTokens
{
    /**
     * Bold pattern.
     *
     * @var string
     */
    public const string BOLD = '/\*\*(.+?)\*\*/s';

    /**
     * Strike pattern.
     *
     * @var string
     */
    public const string STRIKE = '/~~(.+?)~~/s';

    /**
     * Fence pattern.
     *
     * @var string
     */
    public const string FENCE = '/(`{3,})([\w+-]*)\r?\n(.*?)\r?\n?\1(?!`)/s';

    /**
     * Token marker.
     *
     * @var string
     */
    protected const string MARKER = "\x1D";

    /**
     * Strip the tokens.
     *
     * @param string $text Rendered text
     * @return string
     */
    public static function strip(string $text): string
    {
        return str_replace(static::MARKER, '', $text);
    }

    /**
     * Protect the patterns while transforming the text.
     *
     * @param string $text Source text
     * @param array<string, \Closure(array<int|string, string>): string> $patterns Render callbacks keyed by pattern
     * @param \Closure(string): string $transform Text transform
     * @return string
     */
    public static function protect(string $text, array $patterns, Closure $transform): string
    {
        $scope = Security::randomString(8);
        $tokens = [];

        foreach ($patterns as $pattern => $render) {
            $text = preg_replace_callback($pattern, function (array $match) use (&$tokens, $render, $scope): string {
                $key = static::MARKER . $scope . count($tokens) . static::MARKER;
                $tokens[$key] = $render($match);

                return $key;
            }, $text) ?? $text;
        }

        return str_replace(array_reverse(array_keys($tokens)), array_reverse($tokens), $transform($text));
    }
}
