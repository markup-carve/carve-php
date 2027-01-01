<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use Closure;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-I-089, C2-W-125 case eight: the last forms of a group whose caret pairs stand beside a text `^[` and that keeps a
 * loss (carve-js `spellPendingNotes`).
 *
 * @internal
 */
trait PassesPendingNotes
{
    /**
     * The escapes as they are with the caret of each link escaped, for a pair that no note lets form. The form is kept
     * where it has fewer losses.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function spellPendingNotes(Node $document, array $group, bool $first): void
    {
        if ($this->w->lost === []) {
            return;
        }
        $this->spellNotes($document, $group, $first, $this->pendingNoteTexts($group, false), static function (): void {
        });
    }

    /**
     * For a group whose every other form lost a node: every bracket of the text around the `^[` is escaped too, but no
     * note opener; then the closers behind it only, as a bare bracket keeps the note open past a link; then every mark
     * but the brackets and carets, as the key `^` of a reference reads back only behind a bare `^[`.
     *
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     */
    public function spellNoteBrackets(Node $document, array $group, bool $first): void
    {
        $leaves = $this->pendingNoteTexts($group, true);
        foreach ([Atom::OPEN . Atom::CLOSE, Atom::CLOSE] as $brackets) {
            $this->spellNotes($document, $group, $first, $leaves, function () use ($group, $leaves, $brackets): void {
                $this->escapeAroundNotes($group, $leaves, $brackets);
            });
        }
        $this->spellNotes($document, $group, $first, $leaves, function () use ($group, $leaves): void {
            $this->w->caseEightLinks = $this->caretPairs($group);
            $labels = $this->collapsedReferenceTexts($group);
            $this->escapePunctuation(array_filter(
                array_merge(...$leaves),
                static fn (Node $text): bool => !isset($labels[spl_object_id($text)]),
            ));
            $this->escapeAroundNotes($group, $leaves, '');
        }, true);
    }

    /**
     * C2-W-088: the group without an escape before its brackets and carets, also at the start of a pair. Kept where it
     * reads back. It comes before the plain fallback, which would escape every mark of these texts.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     */
    private function keepBareCarets(array $group, bool $lead): bool
    {
        $leaves = $this->pendingNoteTexts($group, true);
        if ($leaves === []) {
            return false;
        }
        $carets = $this->w->caseEightLinks;
        $kept = $this->keepsForm($group, $lead, function () use ($group, $leaves): void {
            $this->w->caseEightLinks = $this->caretPairs($group);
            $this->escapeAroundNotes($group, $leaves, '');
        });
        $this->w->caseEightLinks = $carets;

        return $kept;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $first
     * @param list<list<\MarkupCarve\Carve\Writer\Check\Node>> $leaves
     * @param \Closure(): void $change
     * @param bool $whole Whether the form counts only where it loses nothing.
     */
    private function spellNotes(
        Node $document,
        array $group,
        bool $first,
        array $leaves,
        Closure $change,
        bool $whole = false,
    ): void {
        $w = $this->w;
        if ($leaves === [] || $w->lost === [] || $w->refused() || !$this->roomForRetry()) {
            return;
        }
        $carets = $w->caseEightLinks;
        $w->caseEightLinks = [];
        $this->takeFewerLosses($document, $group, $first, 1, $change, true, $whole);
        $w->caseEightLinks = $carets;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<list<\MarkupCarve\Carve\Writer\Check\Node>> $leaves
     * @param string $brackets
     */
    private function escapeAroundNotes(array $group, array $leaves, string $brackets): void
    {
        // An escape in the label of a collapsed reference would change its key.
        $labels = $this->collapsedReferenceTexts($group);
        foreach ($leaves as $texts) {
            $free = [];
            foreach ($texts as $text) {
                $this->dropLabelEscapes($text);
                if (!isset($labels[spl_object_id($text)])) {
                    $free[] = $text;
                }
            }
            $this->w->roundState()->addEscapes($this->bracketsAroundNote($free, $brackets));
        }
    }

    /**
     * The links and spans below `$group` whose content starts with a caret, by id.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return array<int, \MarkupCarve\Carve\Writer\Check\Node>
     */
    private function caretPairs(array $group): array
    {
        $pairs = [];
        foreach (self::groupNodes($group) as $node) {
            if (($node->kind === NodeType::Link || $node->kind === NodeType::Span) && Compare::leadingCaret($node)) {
                $pairs[spl_object_id($node)] = $node;
            }
        }

        return $pairs;
    }

    /**
     * The texts of each leaf block that holds a caret pair and a text `^[`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $anyPair False for the pairs that no note lets form only.
     *
     * @return list<list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    private function pendingNoteTexts(array $group, bool $anyPair): array
    {
        $labels = $this->collapsedReferenceTexts($group);
        $leaves = [];
        foreach (Round::leafBlocks($group) as $leaf) {
            $texts = [];
            $note = false;
            $pair = false;
            $pending = [$leaf];
            while (($node = array_pop($pending)) !== null) {
                if ($node->kind === NodeType::Text) {
                    $texts[] = $node;
                    $note = $note || (!isset($labels[spl_object_id($node)]) && str_contains($node->value ?? '', Atom::NOTE));

                    continue;
                }
                $pair = $pair || (Compare::leadingCaret($node) && ($anyPair || !Compare::holdsCaretPair($this->w, $node)));
                array_push($pending, ...array_reverse($node->children()));
            }
            if ($note && $pair) {
                $leaves[] = $texts;
            }
        }

        return $leaves;
    }

    /**
     * Only the escapes of brackets and carets give way: one of a block marker or another kind keeps the shape of the
     * leaf.
     */
    private function dropLabelEscapes(Node $text): void
    {
        $id = spl_object_id($text);
        $kept = [];
        foreach ($this->w->escapes[$id] ?? [] as $at) {
            if (!in_array($text->value[$at] ?? '', [Atom::OPEN, Atom::CLOSE, Atom::CARET], true)) {
                $kept[] = $at;
            }
        }
        if (isset($this->w->escapes[$id])) {
            $this->w->escapes[$id] = $kept;
        }
    }

    /**
     * Each `[` that opens no note, and each `]` behind the first note opener, where `$brackets` holds it.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $texts
     * @param string $brackets
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function bracketsAroundNote(array $texts, string $brackets): array
    {
        $found = [];
        $pending = false;
        foreach ($texts as $text) {
            preg_match_all('/\^\[|[[\]]/', $text->value ?? '', $marks, PREG_OFFSET_CAPTURE);
            foreach ($marks[0] as [$mark, $at]) {
                if ($mark === Atom::NOTE) {
                    $pending = true;
                } elseif (str_contains($brackets, $mark) && ($mark === Atom::OPEN || $pending)) {
                    $found[] = new Escape($text, $at);
                }
            }
        }

        return $found;
    }
}
