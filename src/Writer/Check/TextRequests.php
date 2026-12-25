<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Writer\NodeRead;

/**
 * A cheap test in front of the text rules of lint (C2-W-146): where it finds no request, `Linter::writerFindings()`
 * gives no finding for a source that reads back as the tree. A new text rule there needs its shape here.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class TextRequests
{
    /**
     * A tag, a marker before braces, a brace, colon or tilde run, a leading pipe and an opener.
     *
     * @var string
     */
    private const TEXT = '%</?[a-zA-Z]|[*/_~=]\{|~~~|:::|\{[.#_a-zA-Z]|(?:\A|\n)[ \t]*+\||\*[a-zA-Z0-9_]'
        . '|(?<![^\s(\[{\x80-\xff])/[a-zA-Z0-9_]%';

    /**
     * The start of a request that a node of its own, as an abbreviation or a tag, can go on with.
     *
     * @var string
     */
    private const TEXT_END = '%(?:</?|\*|::|~~|\{|(?<![^\s(\[{\x80-\xff])/)\z%';

    /**
     * The same requests in the source, where an escaped mark makes none. A code span can hold the last pipe of a line.
     *
     * @var string
     */
    private const SOURCE = '%\\\\\|[ \t]*+$|\\\\[^\n](*SKIP)(*F)|</?[a-zA-Z]|[*/_~=]\{|~~~|:::[^ \t\n]|\{[.#_a-zA-Z]'
        . '|\*[a-zA-Z0-9_][^*\n\x60{<!\\\\\x25]*+(?:$|[^*])'
        . '|(?<![^\s(\[{\x80-\xff])/[a-zA-Z0-9_][^/\n\x60{<!\\\\\x25]*+(?:$|[^/])'
        . '|\|(?:\\\\[^\n]|[^|\n])++$%m';

    /**
     * What can ask in the source of a target, a label, an alternative text or an attribute value.
     *
     * @var string
     */
    private const VALUE = '%</?[a-zA-Z]|[*/_~=]\{|\{[.#_a-zA-Z]|(?:\A|[\s>])\||~~~|:::%';

    /**
     * The nodes that `values()` reads a string of their own from.
     *
     * @var array<class-string, true>
     */
    private const VALUED = [
        Link::class => true, Image::class => true, FootnoteRef::class => true, Footnote::class => true,
        Xref::class => true, CitationGroup::class => true, CriticComment::class => true, Mention::class => true,
    ];

    public function __construct(private readonly NodeRead $reader)
    {
    }

    /**
     * The top-level blocks with a text that may hold a request.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param string|null $source The source the positions of the tree refer to, null where they refer to another one.
     * @param array<int, true>|null $among The blocks to test, null for all.
     *
     * @return array<int, true>
     */
    public function blocks(Document $tree, ?string $source, ?array $among = null): array
    {
        $blocks = [];
        $children = $this->reader->childList($tree);
        foreach ($among === null ? $children : array_intersect_key($children, $among) as $index => $block) {
            if (($source === null || $this->asksIn($block, $source)) && $this->holds($block)) {
                $blocks[$index] = true;
            }
        }

        return $blocks;
    }

    /**
     * The blocks of the groups whose written source shows a request.
     *
     * @param string $source
     * @param array<int, GroupRange> $groups
     *
     * @return array<int, true>
     */
    public function among(string $source, array $groups): array
    {
        $blocks = [];
        foreach ($groups as [$first, $last, $start, $end]) {
            if (preg_match(self::SOURCE, substr($source, $start, $end - $start)) !== 0) {
                $blocks += array_fill($first, $last - $first + 1, true);
            }
        }

        return $blocks;
    }

    private function asksIn(AstNode $block, string $source): bool
    {
        $pos = $block->pos ?? null;

        return !$pos instanceof Position
            || preg_match(self::SOURCE, substr($source, $pos->startOffset, $pos->endOffset - $pos->startOffset)) !== 0;
    }

    private function holds(AstNode $root): bool
    {
        $pending = [$root];
        while (($node = array_pop($pending)) !== null) {
            if ((isset($node->attrs) || isset(self::VALUED[$node::class])) && $this->asksInValues($node)) {
                return true;
            }
            foreach ($this->reader->walkedValues($node) as $slot) {
                if (is_array($slot) ? $this->slotHolds($slot, $pending) : !$slot instanceof AstNode) {
                    return true;
                }
                if ($slot instanceof AstNode) {
                    $pending[] = $slot;
                }
            }
        }

        return false;
    }

    private function asksInValues(AstNode $node): bool
    {
        return $this->copiesCloser($node) || preg_match(self::VALUE, $this->values($node)) === 1;
    }

    /**
     * The strings of a node that lint reads as text of their line.
     */
    private function values(AstNode $node): string
    {
        $attrs = $node->attrs ?? null;
        $values = $attrs instanceof Attributes ? implode("\n", array_column($attrs->keyValues ?? [], 1)) : '';

        return $values . match (true) {
            $node instanceof Link => $node->href . $node->tooltip . $node->key,
            $node instanceof Image => $node->src . $node->alt . $node->tooltip . $node->key,
            $node instanceof FootnoteRef, $node instanceof Footnote => $node->key,
            $node instanceof Xref => $node->key . $node->href,
            $node instanceof CitationGroup => $node->raw,
            $node instanceof CriticComment => $node->value,
            $node instanceof Mention => $node->label,
            default => '',
        };
    }

    /**
     * Whether a closer before an attribute block can ask through a copy of its mark in the span.
     */
    private function copiesCloser(AstNode $node): bool
    {
        if ((!$node instanceof Strong && !$node instanceof Emphasis) || $node->attrs === null) {
            return false;
        }
        foreach ($node->children as $child) {
            if (!$child instanceof Text || strpbrk($child->value, '*/') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int|string, DecodedValue> $slot
     * @param list<\MarkupCarve\Carve\Ast\Node> $pending Takes the nodes of the slot.
     */
    private function slotHolds(array $slot, array &$pending): bool
    {
        $run = '';
        foreach ($slot as $child) {
            if ($child instanceof Text) {
                $run .= $child->value;

                continue;
            }
            $ends = $child instanceof SoftBreak || $child instanceof HardBreak || $child instanceof Code;
            if ($run !== '' && (preg_match(self::TEXT, $run) === 1 || (!$ends && preg_match(self::TEXT_END, $run) === 1))) {
                return true;
            }
            $run = '';
            // A break holds nothing, and a code span only its attributes.
            if ($child instanceof AstNode && (!$ends || isset($child->attrs))) {
                $pending[] = $child;
            }
        }

        return $run !== '' && preg_match(self::TEXT, $run) === 1;
    }
}
