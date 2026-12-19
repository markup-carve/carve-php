<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Layout\Layout;

/**
 * Certifies the first source of an internally built tree before the writer starts its repair rounds.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteGeneratedCertificate
{
    /**
     * The walk `generatedReadsBack()` proves a read-back equal with; its prints are never taken.
     */
    private ?ReadbackPrint $readbackEquality = null;

    /**
     * The closed grammar of generated nodes with no structural slots beyond children and table columns.
     *
     * @var array<class-string<\MarkupCarve\Carve\Ast\Node>, true>
     */
    private const PLAIN_GENERATED_NODES = [
        Document::class => true, Paragraph::class => true, Heading::class => true,
        ListNode::class => true, ListItem::class => true, CodeBlock::class => true,
        Table::class => true, TableColumn::class => true, TableHead::class => true,
        TableBody::class => true, TableRow::class => true, TableCell::class => true,
        CellParagraph::class => true, Text::class => true, Code::class => true,
        Strong::class => true, Emphasis::class => true,
    ];

    /**
     * A lossless local source whose escape ownership is decided can be checked once, instead of doing the full repair.
     * Supplied trees keep the ordinary procedure.
     *
     * @param \MarkupCarve\Carve\Writer\WriteResult|null $early
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     * @param \MarkupCarve\Carve\Writer\WriteResult $result
     * @param array<string, array<int, true>> $localEscapes
     * @param bool $undecided
     * @param bool $risk
     * @param bool $quoteOnly
     */
    private function certifiedGeneratedWrite(
        ?WriteResult $early,
        Node $tree,
        ?Layout $layout,
        array $options,
        WriteResult $result,
        array $localEscapes,
        bool $undecided,
        bool $risk,
        bool $quoteOnly,
    ): ?WriteResult {
        if ($early !== null) {
            return $early;
        }
        if (
            $this->readsSupplied || $risk || $undecided || $result->diagnostics !== []
            || $localEscapes === [] || !$this->hasPlainGeneratedText($tree)
        ) {
            return null;
        }
        // A literal bracket pair or code run can read back even though a later writer round removes a redundant
        // escape. Let that round choose the canonical spelling.
        if (
            str_contains($result->source, '\\]\\[') || str_contains($result->source, '\\][')
            || preg_match('~\\\\`[A-Za-z0-9 ]+\\\\?`~', $result->source) === 1
        ) {
            return null;
        }
        if (
            $quoteOnly && $this->quotesOnlyGeneratedWrite($tree, $localEscapes, $result->source)
        ) {
            return $result;
        }

        return $this->generatedReadsBack($result->source, $tree, $layout, $options) ? $result : null;
    }

    /**
     * `readsBack()` of the source against the trimmed tree, with the read-back compared to that tree node by node first;
     * only a pair the walk cannot prove equal is printed.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     */
    private function generatedReadsBack(string $source, Node $tree, ?Layout $layout, array $options): bool
    {
        if (isset($options['extensions']) || isset($this->readPrints[$source]) || $this->lossTarget !== null) {
            return $this->readsBack($source, $this->trimmedPrint($tree, $layout, $options), $options);
        }
        $read = $this->compare->memoActive()
            ? $this->compare->read($source, $options, printed: true)
            : $this->compare->unpositioned($source);
        $removed = [];
        $trimmed = $this->text->trimmedTrees->of($tree, $this->tableFormats($layout, $options), $removed);
        $this->readbackEquality ??= new ReadbackPrint(new ReadonlyInput(kinds: true, readBack: true, nodeIds: false));
        if ($this->readbackEquality->proven($read, $trimmed)) {
            return true;
        }

        return $this->readsBack($source, $this->trimmedPrint($tree, $layout, $options), $options, read: $read);
    }

    /**
     * The decided local escapes are exactly text quotes, with no other backslash in the source. Quote escaping is
     * intrinsic to the text's spelling and cannot be removed by a later block or inline repair round.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, array<int, true>> $escapes
     * @param string $source
     */
    private function quotesOnlyGeneratedWrite(Node $tree, array $escapes, string $source): bool
    {
        $count = 0;
        foreach ($escapes as $path => $offsets) {
            if (!str_starts_with($path, '/')) {
                return false;
            }
            $at = $tree;
            foreach (explode('/', substr($path, 1)) as $part) {
                $at = $this->nodeRead->step($at, $part);
                if ($at === null) {
                    return false;
                }
            }
            if (!$at instanceof Text) {
                return false;
            }
            foreach (array_keys($offsets) as $offset) {
                if (($at->value[$offset] ?? null) !== '"') {
                    return false;
                }
                $count++;
            }
        }

        return $count > 0 && substr_count($source, Atom::ESCAPE) === $count;
    }

    /**
     * Only text with no Carve delimiter, escape, caret, or line feed can use the generated certificate. A text value
     * outside this closed alphabet can influence a later repair round even when the first source reads back.
     */
    private function hasPlainGeneratedText(Node $node): bool
    {
        if (
            !isset(self::PLAIN_GENERATED_NODES[$node::class]) || ($node->metadata ?? null) !== null
            || ($node->caption ?? null) !== null || ($node->title ?? null) !== null
        ) {
            return false;
        }
        if ($node instanceof Text) {
            return !$this->unsafeGeneratedText($node->value);
        }
        if (
            $node instanceof Document || $node instanceof ListNode || $node instanceof ListItem
            || $node instanceof Table || $node instanceof TableHead || $node instanceof TableBody
            || $node instanceof TableRow || $node instanceof TableCell
        ) {
            return $this->hasPlainGeneratedBlockChildren($node);
        }
        if (
            $node instanceof Paragraph || $node instanceof Heading || $node instanceof CellParagraph
            || $node instanceof Strong || $node instanceof Emphasis
        ) {
            return $this->hasPlainGeneratedInlineChildren($node);
        }

        return true;
    }

    private function hasPlainGeneratedBlockChildren(
        Document|ListNode|ListItem|Table|TableHead|TableBody|TableRow|TableCell $node,
    ): bool {
        foreach ($node->children as $child) {
            if (!$child instanceof Node || !$this->hasPlainGeneratedText($child)) {
                return false;
            }
        }
        if ($node instanceof Table) {
            foreach ($node->columns as $column) {
                if (!$this->hasPlainGeneratedText($column)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function hasPlainGeneratedInlineChildren(Paragraph|Heading|CellParagraph|Strong|Emphasis $node): bool
    {
        $previousWasText = false;
        foreach ($node->children as $child) {
            if ($child instanceof Text) {
                if ($previousWasText) {
                    return false;
                }
                $previousWasText = true;
            } else {
                $previousWasText = false;
            }
            if (!$child instanceof Node || !$this->hasPlainGeneratedText($child)) {
                return false;
            }
        }

        return true;
    }

    private function unsafeGeneratedText(string $value): bool
    {
        if (strpbrk($value, "{}[]`^\\\\/*~%#|<>!_\r\n+-.:)=") === false) {
            return false;
        }

        return preg_match('/[{}\[\]`^\\\\\/*~%#|<>!\r\n]/u', $value) === 1
            || preg_match('/(?<![A-Za-z0-9])_|_(?![A-Za-z0-9])/u', $value) === 1
            || $this->hasUnsafeGeneratedPlus($value)
            || $this->hasUnsafeGeneratedEquals($value)
            || str_contains($value, Tables::SMART_SOURCES['en_dash'])
            || str_contains($value, Tables::SMART_SOURCES['ellipsis'])
            || preg_match('/[A-Za-z0-9]::[A-Za-z0-9]/', $value) === 1
            || (str_contains($value, Shape::DIV_FENCE) && substr_count($value, Shape::COLON) > Shape::DIV_MIN)
            || preg_match('/\A(?:[' . Shape::BULLET_CLASS . '] |\d+[' . Shape::ORDERED_CLASS . '] )/', $value) === 1;
    }

    /**
     * A plus between words or numbers cannot start a pair or a block; every other plus uses repair.
     */
    private function hasUnsafeGeneratedPlus(string $value): bool
    {
        return str_contains($value, '+')
            && str_contains(preg_replace('/[A-Za-z0-9] ?\+ ?[A-Za-z0-9]/', '', $value) ?? $value, '+');
    }

    /**
     * An equals between words or numbers cannot start a pair or a block; every other equals uses repair.
     */
    private function hasUnsafeGeneratedEquals(string $value): bool
    {
        return str_contains($value, '=')
            && str_contains(preg_replace('/[A-Za-z0-9] ?= ?[A-Za-z0-9]/', '', $value) ?? $value, '=');
    }
}
