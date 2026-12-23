<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-I-087, C2-I-089: whether a pending text `^[` lets a caret pair be a link or span. The label behind `[^` runs to the
 * next `]`, so the pair forms only where it has no label or where its content spells a `]` before its own closer.
 *
 * @internal
 */
final class PendingNotePair
{
    public static function forms(Node $pair): bool
    {
        $children = $pair->children();
        $label = substr($children[0]->value ?? '', strlen(Atom::CARET));

        return (count($children) === 1 && trim($label, " \t\n") === '') || self::spellsCloser($children);
    }

    /**
     * Whether the written content holds a `]`. A text `]` without its `[` takes a backslash and does not count.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private static function spellsCloser(array $nodes): bool
    {
        $depth = 0;
        foreach ($nodes as $node) {
            if ($node->kind !== NodeType::Text) {
                if (self::nodeSpellsCloser($node)) {
                    return true;
                }

                continue;
            }
            $value = $node->value ?? '';
            for ($at = strcspn($value, '[]'), $n = strlen($value); $at < $n; $at += 1 + strcspn($value, '[]', $at + 1)) {
                if ($value[$at] === Atom::OPEN) {
                    $depth++;
                } elseif ($depth > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function nodeSpellsCloser(Node $node): bool
    {
        return isset(Compare::BRACKETED[$node->type])
            || $node->kind === NodeType::FootnoteRef
            || str_contains($node->value ?? $node->string('href') ?? '', Atom::CLOSE)
            || self::spellsCloser($node->children());
    }
}
