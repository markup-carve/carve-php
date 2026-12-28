<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * Internal engine type.
 *
 * @internal
 */
final class Notes
{
    /**
     * The nodes the scan of a text note reads through.
     *
     * @var list<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const TRANSPARENT = [NodeType::Strong, NodeType::Emphasis, NodeType::Span];

    public function __construct(private readonly Check $c)
    {
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $roots
     * @param bool $allPairs
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public static function earlyTextNoteClosers(WriterState $w, array $roots, bool $allPairs = false): array
    {
        $found = [];
        $pending = $roots;
        $inNote = [];
        while (($node = array_pop($pending)) !== null) {
            $children = $node->children();
            // C2-I-089: a caret bracket inside an inline footnote is text, so no note is pending there.
            $note = $node->kind === NodeType::InlineFootnote || isset($inNote[spl_object_id($node)]);
            foreach ($note ? $children : [] as $child) {
                $inNote[spl_object_id($child)] = true;
            }
            self::scanTextNoteClosers($w, $children, $found, $allPairs, !$note);
            array_push($pending, ...$children);
        }

        return $found;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $found
     * @param bool $allPairs Stage B (C2-W-088): every caret pair, not only a lone caret link, takes the case.
     * @param bool $late Whether a closer behind the caret pair takes it too.
     */
    private static function scanTextNoteClosers(
        WriterState $w,
        array $children,
        array &$found,
        bool $allPairs,
        bool $late,
    ): void {
        $pair = static fn (Node $child): bool => $child->kind === NodeType::Link
            && ($allPairs ? Compare::holdsCaretPair($w, $child) : self::caretLink($child));
        $holdsPair = $w->noteRounds ? static fn (Node $child): bool => Compare::holdsCaretPair($w, $child) : $pair;
        if (array_filter($children, $holdsPair) === []) {
            return;
        }
        // With its closers escaped the note stays open, so each `]` at its own depth closes it early.
        $scan = new TextNoteScan($allPairs && $late);
        foreach ($children as $child) {
            self::scanTextNoteChild($w, $child, $scan, $found, $pair, $allPairs);
        }
    }

    /**
     * A transparent inline node does not end a text-note opener before a later caret pair (Stage B).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param \MarkupCarve\Carve\Writer\Check\Node $child
     * @param \MarkupCarve\Carve\Writer\Check\TextNoteScan $scan
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $found
     * @param \Closure(\MarkupCarve\Carve\Writer\Check\Node): bool $pair
     * @param bool $allPairs
     */
    private static function scanTextNoteChild(
        WriterState $w,
        Node $child,
        TextNoteScan $scan,
        array &$found,
        Closure $pair,
        bool $allPairs,
    ): void {
        if ($child->kind === NodeType::Text) {
            if ($scan->waiting && strpbrk($child->value ?? '', Atom::OPEN . Atom::CLOSE) !== false) {
                // A bracket behind the escaped caret can close the note, so the rounds decide.
                $scan->reset();
            }
            array_push($found, ...$scan->scan($child, $allPairs, $w->noteRounds ? $w->escapesOf($child) : []));

            return;
        }
        $taken = $scan->closers !== [] && $pair($child);
        $scan->enter($w, $child, $taken);
        if ($taken) {
            array_push($found, ...$scan->closers);
            $scan->passCaretPair();
            $form = $child->field('refForm');
            $raw = $w->recordedRaw($child);
            if ($form !== 'collapsed' && $form !== 'shortcut' && ($raw === null || str_starts_with($raw, Atom::REFERENCE))) {
                $w->caseEightLinks[spl_object_id($child)] = $child;
            }
        } elseif ($allPairs && in_array($child->kind, self::TRANSPARENT, true)) {
            foreach ($child->children() as $nested) {
                if ($nested->kind === NodeType::Text) {
                    array_push($found, ...$scan->scan($nested, true, $w->noteRounds ? $w->escapesOf($nested) : []));
                } elseif ($w->noteRounds && ($pair($nested) || in_array($nested->kind, self::TRANSPARENT, true))) {
                    // C2-I-089: the note can stand before the node that holds the caret pair.
                    self::scanTextNoteChild($w, $nested, $scan, $found, $pair, true);
                }
            }

            return;
        } elseif ($allPairs && ($child->kind === NodeType::Code || $child->isBreak())) {
            $scan->caret = false;

            return;
        } elseif ((!$allPairs && $child->isBreak()) || ($allPairs && $scan->staysPending($w, $child))) {
            return;
        }
        $scan->reset();
    }

    private static function caretLink(Node $node): bool
    {
        $children = $node->children();

        return $node->kind === NodeType::Link && count($children) === 1 && $children[0]->kind === NodeType::Text
            && $children[0]->value === Atom::CARET;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $roots
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public static function earlyLoneNoteBrackets(WriterState $w, array $roots): array
    {
        $check = new Check($w);
        $found = [];
        $pending = $roots;
        while (($node = array_pop($pending)) !== null) {
            if ($node->kind === NodeType::InlineFootnote) {
                array_push($found, ...$check->notes()->earlyNoteOpeners($node));
            }
            $children = $node->children();
            $check->notes()->priorNoteOpeners($children, $found);
            array_push($pending, ...$children);
        }

        return $found;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $found
     */
    private function priorNoteOpeners(array $children, array &$found): void
    {
        $open = [];
        foreach ($children as $child) {
            if ($child->kind === NodeType::Text) {
                $value = $child->value ?? '';
                for ($at = 0, $n = strlen($value); $at < $n; $at++) {
                    if (substr($value, $at, 2) === Atom::NOTE) {
                        $open[] = new Escape($child, $at + 1);
                        $at++;
                    } elseif ($value[$at] === Atom::CLOSE && $open !== []) {
                        array_pop($open);
                    }
                }
            } elseif ($child->kind === NodeType::InlineFootnote && $this->earlyNoteOpeners($child) !== []) {
                array_push($found, ...$open);
            }
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function earlyNoteOpeners(Node $node): array
    {
        if ($node->kind !== NodeType::InlineFootnote) {
            return [];
        }
        $children = $node->children();
        $hasCaret = false;
        foreach ($children as $child) {
            if ($child->kind !== NodeType::Text) {
                return [];
            }
            $hasCaret = $hasCaret || str_contains($child->value ?? '', Atom::NOTE);
        }
        if (!$hasCaret) {
            return [];
        }
        $open = $this->unclosedOpeners($children);
        $first = $open[0] ?? null;
        if ($first === null) {
            return [];
        }
        $before = '';
        foreach ($children as $child) {
            $before .= $child === $first->node ? substr($child->value ?? '', 0, $first->at) : ($child->value ?? '');
            if ($child === $first->node) {
                break;
            }
        }

        return str_contains($before, Atom::CLOSE) ? [] : $open;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $children
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function unclosedOpeners(array $children): array
    {
        $open = [];
        foreach ($children as $child) {
            $value = $child->value ?? '';
            for ($at = 0, $n = strlen($value); $at < $n; $at++) {
                $char = $value[$at];
                if (($char !== Atom::OPEN && $char !== Atom::CLOSE) || $this->c->compare()->isEscaped($child, $at)) {
                    continue;
                }
                if ($char === Atom::OPEN) {
                    $open[] = new Escape($child, $at);
                } else {
                    array_pop($open);
                }
            }
        }

        return $open;
    }
}
