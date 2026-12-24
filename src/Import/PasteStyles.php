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
    public function of(HtmlNode $node): array
    {
        $parts = array_column((new CssParts($node->attr('style') ?? ''))->all, 0);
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

    public function last(HtmlNode $node, string $name): ?string
    {
        $value = null;
        foreach ($this->of($node) as $entry) {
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
    public function filter(HtmlNode $node, Closure $drop): void
    {
        if (!$node->has('style')) {
            return;
        }
        $kept = [];
        foreach ($this->of($node) as $entry) {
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
