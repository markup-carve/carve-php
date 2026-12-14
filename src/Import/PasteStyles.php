<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use Closure;

/**
 * CSS declarations read by producer-specific paste passes. Semicolons inside functions and quoted strings stay in a value.
 *
 * @internal
 */
final class PasteStyles
{
    /**
     * @return array<\MarkupCarve\Carve\Import\CssDeclaration>
     */
    public static function of(HtmlNode $node): array
    {
        $style = $node->attr('style') ?? '';
        $parts = [];
        $start = 0;
        $depth = 0;
        $quote = '';
        $escaped = false;
        for ($at = 0, $length = strlen($style); $at < $length; $at++) {
            $char = $style[$at];
            if ($escaped) {
                $escaped = false;
            } elseif ($quote !== '') {
                $escaped = $char === '\\';
                if ($char === $quote) {
                    $quote = '';
                }
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($char === ';' && $depth === 0) {
                $parts[] = substr($style, $start, $at - $start);
                $start = $at + 1;
            }
        }
        $parts[] = substr($style, $start);
        $out = [];
        foreach ($parts as $part) {
            $colon = strpos($part, ':');
            if ($colon !== false) {
                $name = strtolower(trim(substr($part, 0, $colon)));
                $value = trim(substr($part, $colon + 1));
                $out[] = new CssDeclaration($name, $value, false, trim($part));
            }
        }

        return $out;
    }

    public static function last(HtmlNode $node, string $name): ?string
    {
        $value = null;
        foreach (self::of($node) as $entry) {
            if ($entry->name === $name) {
                $value = $entry->value;
            }
        }

        return $value;
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \Closure(string): bool $drop
     */
    public static function filter(HtmlNode $node, Closure $drop): void
    {
        if (!$node->has('style')) {
            return;
        }
        $kept = [];
        foreach (self::of($node) as $entry) {
            if (!$drop($entry->name)) {
                $kept[] = $entry->name . ': ' . $entry->value;
            }
        }
        if ($kept === []) {
            unset($node->attrs['style']);
        } else {
            $node->attrs['style'] = implode('; ', $kept);
        }
    }
}
