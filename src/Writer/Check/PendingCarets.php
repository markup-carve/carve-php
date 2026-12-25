<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-I-089, C2-W-125 case five: behind a text `^[` that nothing has closed, the caret of a link or span whose text is a
 * lone caret opens no footnote reference, so it is written bare. The scan of one inline sequence.
 *
 * @internal
 */
final class PendingCarets
{
    /**
     * The nodes that end no pending note.
     *
     * @var list<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const TRANSPARENT = [NodeType::Strong, NodeType::Emphasis, NodeType::Span];

    private PendingNoteText $note;

    private bool $nested = false;

    /**
     * Whether a link that no note lets form stands behind the closers of the note.
     */
    private bool $waiting = false;

    /**
     * The last link or span kept bare, which a later reference with a caret key takes back (C2-W-075).
     */
    private ?Node $kept = null;

    public function __construct(private readonly WriterState $w)
    {
        $this->note = new PendingNoteText();
    }

    /**
     * Records the links and spans of the group whose caret stays bare with the escapes placed so far.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     */
    public function keep(array $group): void
    {
        $pending = $group;
        while (($node = array_pop($pending)) !== null) {
            // A caret pair in an inline footnote is text, and its caret takes no backslash anyway.
            if ($node->kind === NodeType::InlineFootnote) {
                continue;
            }
            $children = $node->children();
            if (count($children) > 1 && $this->holdsCaretLabel($children)) {
                (new self($this->w))->sequence($children);
            }
            array_push($pending, ...$children);
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private function holdsCaretLabel(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (
                $this->isCaretLabel($node)
                || (in_array($node->kind, self::TRANSPARENT, true) && $this->holdsCaretLabel($node->children()))
            ) {
                return true;
            }
        }

        return false;
    }

    private function isCaretLabel(Node $node): bool
    {
        if ($node->kind !== NodeType::Link && $node->kind !== NodeType::Span) {
            return false;
        }
        $children = $node->children();

        return count($children) === 1 && $children[0]->kind === NodeType::Text && $children[0]->value === Atom::CARET;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private function sequence(array $nodes): void
    {
        $this->note->startSequence();
        foreach ($nodes as $node) {
            if ($node->kind === NodeType::Text) {
                $this->note->read($node->value ?? '', $this->w->escapesOf($node));
            } else {
                $this->node($node);
            }
        }
        $this->note->startSequence();
    }

    private function node(Node $node): void
    {
        $this->note->enter($node->kind === NodeType::Span);
        $this->takeBack($node);
        $id = spl_object_id($node);
        if (isset($this->w->pendingCarets[$id]) && $this->note->seen && $this->note->closers === 0) {
            unset($this->w->caseEightLinks[$id]);
        }
        $label = $this->isCaretLabel($node);
        $pending = $label && $this->note->pending($this->nested);
        if ($pending) {
            $this->keepBare($node);
        }
        $taken = $pending || ($label && $node->kind === NodeType::Link && $this->note->closers > $this->note->outside);
        if (!$taken && in_array($node->kind, self::TRANSPARENT, true)) {
            $this->wrapper($node);
        } elseif ($node->kind === NodeType::Code || $node->isBreak()) {
            $this->note->cross();
        } elseif ($taken || !$this->staysPending($node)) {
            $this->note->close();
            $this->waiting = false;
        }
    }

    private function wrapper(Node $node): void
    {
        $nested = $this->nested;
        $this->nested = true;
        $outer = $this->note->enterWrapper();
        $this->sequence($node->children());
        $this->note->leaveWrapper($outer);
        $this->nested = $nested;
    }

    /**
     * Whether a node that took no closers leaves the note pending. A link that no note lets form does: its caret takes a
     * backslash.
     */
    private function staysPending(Node $node): bool
    {
        if ($this->nested && $node->kind !== NodeType::InlineFootnote) {
            return true;
        }
        if ($this->note->closers > 0 && Compare::leadingCaret($node) && !Compare::holdsCaretPair($this->w, $node)) {
            $this->waiting = true;
        }

        return $this->waiting && ($node->kind === NodeType::Link || $node->kind === NodeType::Span);
    }

    private function keepBare(Node $node): void
    {
        $this->kept = null;
        $raw = $this->w->recordedRaw($node);
        if (
            $node->kind === NodeType::Span
            || (!in_array($node->field('refForm'), Position::CONTENT_KEYS, true)
                && ($raw === null || str_starts_with($raw, Atom::REFERENCE)))
        ) {
            $this->kept = $node;
            $id = spl_object_id($node);
            if (!isset($this->w->caseEightLinks[$id])) {
                $this->w->pendingCarets[$id] = true;
                $this->w->caseEightLinks[$id] = $node;
            }
        }
    }

    /**
     * A collapsed or shortcut reference cannot escape the caret of its key, so it takes the note from the label before.
     */
    private function takeBack(Node $node): void
    {
        if ($this->kept === null) {
            return;
        }
        $pending = [$node];
        while (($at = array_pop($pending)) !== null) {
            $key = $at->kind === NodeType::Link && in_array($at->field('refForm'), Position::CONTENT_KEYS, true) ? $at->field('key') : null;
            if (is_string($key) && str_starts_with($key, Atom::CARET)) {
                unset($this->w->caseEightLinks[spl_object_id($this->kept)]);
                $this->kept = null;

                return;
            }
            array_push($pending, ...$at->children());
        }
    }
}
