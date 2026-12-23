<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use UnitEnum;

/**
 * C2-I-087, C2-I-089: whether a pending text `^[` lets a caret pair be a link or span. The label behind `[^` runs to the
 * next `]`, so the pair forms only where it has no label or where its content spells a `]` before its own closer.
 *
 * @internal
 */
final class PendingNotePair
{
    private int $depth = 0;

    private bool $blank = true;

    public function __construct(private readonly WriterState $w, private readonly Node $pair)
    {
    }

    public function forms(): bool
    {
        return $this->endsLabel($this->pair->children(), strlen(Atom::CARET)) || $this->blank;
    }

    /**
     * Whether the written content ends the label early: with a `]`, or with a line comment, which leaves it unclosed
     * (C2-I-077). A text `]` without its `[` takes a backslash and does not count. A label reads a code span as plain
     * characters (C2-I-076), so its value ends the label too.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $from Where the first text is read from.
     */
    private function endsLabel(array $nodes, int $from = 0): bool
    {
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::Text) {
                if ($this->textEndsLabel(substr($node->value ?? '', $from))) {
                    return true;
                }
            } elseif ($node->isBreak()) {
                // C2-I-087: the backslash that a hard break is written with is content of the label.
                $this->blank = $this->blank && ($node->kind !== NodeType::HardBreak || (new BareBreaks($this->w))->holds($node));
            } else {
                $this->blank = false;
                if ($this->spellsCloser($node) || $this->endsLabel($node->children())) {
                    return true;
                }
            }
            $from = 0;
        }

        return false;
    }

    private function textEndsLabel(string $value): bool
    {
        $this->blank = $this->blank && trim($value, " \t\n") === '';
        $brackets = Atom::OPEN . Atom::CLOSE;
        for ($at = strcspn($value, $brackets), $n = strlen($value); $at < $n; $at += 1 + strcspn($value, $brackets, $at + 1)) {
            if ($value[$at] === Atom::OPEN) {
                $this->depth++;
            } elseif ($this->depth > 0) {
                return true;
            }
        }

        return false;
    }

    private function spellsCloser(Node $node): bool
    {
        if (
            isset(Position::BRACKETED[$node->type]) || $node->kind === NodeType::FootnoteRef || $node->kind === NodeType::CitationGroup
            || ($node->kind === NodeType::Comment && $node->field('form') === 'line')
        ) {
            return true;
        }
        $found = false;
        $fields = $node->fieldMap();
        array_walk_recursive($fields, static function (string|int|float|bool|UnitEnum|null $field) use (&$found): void {
            $found = $found || (is_string($field) && preg_match('/\]|[ \t\n]%%/', $field) === 1);
        });

        return $found;
    }
}
