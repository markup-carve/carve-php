<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use Closure;

/**
 * CSS declarations read by producer-specific paste passes. A semicolon in a function, a quoted string or a comment
 * stays in its declaration, and a comment is no part of a name or a value.
 *
 * @internal
 */
final class PasteStyles
{
    /**
     * A comment that stands alone gives a declaration without a name.
     *
     * @return array<\MarkupCarve\Carve\Import\CssDeclaration>
     */
    public function of(HtmlNode $node): array
    {
        $out = [];
        foreach ((new CssParts($node->attr('style') ?? ''))->all as $part) {
            $colon = strpos($part->bare, ':');
            if ($colon !== false) {
                $name = strtolower(trim(substr($part->bare, 0, $colon), CssPart::WS));
                $value = trim(substr($part->bare, $colon + 1), CssPart::WS);
                $out[] = new CssDeclaration($name, $value, false, $part->spaced());
            } elseif (count($part->runs) > 1) {
                $out[] = new CssDeclaration('', '', false, $part->spaced());
            }
        }

        return $out;
    }

    public function last(HtmlNode $node, string $name): ?string
    {
        $style = $node->attr('style') ?? '';
        // A comment can stand inside the name.
        if (stripos($style, $name) === false && !str_contains($style, '/*')) {
            return null;
        }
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
                $kept[] = $entry->text;
            }
        }
        if ($kept === []) {
            unset($node->attrs['style']);
        } else {
            $node->attrs['style'] = implode('; ', $kept);
        }
    }
}
