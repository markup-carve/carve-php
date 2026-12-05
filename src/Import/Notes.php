<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Inline\Chars;
use WeakMap;

/**
 * The footnote section (C2-M-061 to C2-M-064, C2-H-089, C2-H-194): its notes are recorded before the references to
 * them are read.
 *
 * @internal
 */
final class Notes
{
    /**
     * carve#7561: elements of a bridged format, by whether its renderer wrote them as note markup. The footnote roles,
     * classes and data attributes of any other element are the author's. A property would cost every HTML node memory.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, bool>|null
     */
    private static ?WeakMap $generated = null;

    public static function settle(HtmlNode $node, bool $note): void
    {
        self::$generated ??= new WeakMap();
        self::$generated[$node] = $note;
    }

    public static function isSettled(HtmlNode $node): bool
    {
        return self::$generated !== null && isset(self::$generated[$node]);
    }

    public static function isAuthored(HtmlNode $node): bool
    {
        return self::$generated !== null && (self::$generated[$node] ?? true) === false;
    }

    public static function hasMarker(HtmlNode $node): bool
    {
        return $node->isElement('section') && !self::isAuthored($node)
            && ($node->attr('role') === 'doc-endnotes' || in_array('footnotes', $node->classes(), true));
    }

    public static function isSection(HtmlNode $node): bool
    {
        if ($node->noteSection !== null) {
            return $node->noteSection;
        }

        return $node->noteSection = self::hasMarker($node) && $node->firstElement('ol') !== null;
    }

    /**
     * carve#7561: tell the note markup of a Djot render from the elements that only carry such attributes.
     */
    public static function settleDjot(HtmlNode $root): void
    {
        $pending = $root->elements();
        while ($pending !== []) {
            $node = array_pop($pending);
            // Only these elements are read as note markup.
            if ($node->name === 'a' || $node->name === 'sup' || $node->name === 'section') {
                self::settle($node, self::isDjotMarkup($node));
            }
            foreach ($node->children as $child) {
                if ($child->isElement()) {
                    $pending[] = $child;
                }
            }
        }
    }

    /**
     * `DjotHtmlRenderer` opens a note reference with its id and its label, where a link opens with its destination, and
     * the note section with a rule, where every other section opens with its heading.
     */
    private static function isDjotMarkup(HtmlNode $node): bool
    {
        if ($node->name === 'section') {
            return ($node->elements()[0] ?? null)?->name === 'hr';
        }

        return $node->name === 'a'
            && array_slice(array_keys($node->attrs), 0, 4) === ['id', 'href', 'role', 'data-carve-footnote-label'];
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     */
    public static function collect(array $nodes, ImportContext $context): void
    {
        $pending = $nodes;
        $sections = [];
        $referenced = [];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!$node->isElement() || Elements::isRawSpan($node)) {
                continue;
            }
            if (self::isSection($node)) {
                $sections[] = $node;
            } else {
                self::recordReference($node, $referenced);
            }
            // A note can hold the reference to another note.
            array_push($pending, ...$node->children);
        }
        foreach (array_reverse($sections) as $section) {
            self::collectSection($section, $referenced, $context);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<string, array<string|null>> $referenced
     */
    private static function recordReference(HtmlNode $node, array &$referenced): void
    {
        $href = $node->attr('href');
        if (
            !$node->isElement('a') || $href === null || !str_starts_with($href, '#')
            || $node->attr('role') !== 'doc-noteref' || self::isAuthored($node)
        ) {
            return;
        }
        $referenced[substr($href, 1)][] = $node->attr('data-carve-footnote-label');
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<string, array<string|null>> $referenced
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     */
    private static function collectSection(HtmlNode $node, array $referenced, ImportContext $context): void
    {
        $list = $node->firstElement('ol');
        foreach ($list === null ? [] : $list->elements() as $item) {
            if ($item->name !== 'li') {
                continue;
            }
            self::dropBacklinks($item);
            $id = $item->attr('id');
            if ($id !== null && $id !== '') {
                $context->notes[$id] = self::entry($item, $referenced[$id] ?? null, $context);
            }
        }
    }

    /**
     * C2-M-063, C2-H-091: the backlinks a render adds to the last paragraph of a note, with the spaces before them.
     */
    private static function dropBacklinks(HtmlNode $item): void
    {
        $elements = $item->elements();
        $last = $elements[count($elements) - 1] ?? null;
        if ($last === null || $last->name !== 'p') {
            return;
        }
        $nodes = $last->children;
        $end = count($nodes);
        $found = false;
        while ($end > 0 && (InlineCarriers::isBacklink($nodes[$end - 1]) || $nodes[$end - 1]->isBlank())) {
            $found = $found || InlineCarriers::isBacklink($nodes[$end - 1]);
            $end--;
        }
        if (!$found) {
            return;
        }
        $kept = array_slice($nodes, 0, $end);
        $blank = array_filter($kept, static fn (HtmlNode $n): bool => !$n->isBlank()) === [];
        if ($blank) {
            $item->children = array_values(array_filter($item->children, static fn (HtmlNode $n): bool => $n !== $last));

            return;
        }
        $tail = $kept[count($kept) - 1];
        if ($tail->isText()) {
            $tail->name = rtrim($tail->name, " \t");
        }
        $last->children = $kept;
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $item
     * @param array<string|null>|null $references
     * @param \MarkupCarve\Carve\Import\ImportContext $context
     *
     * @return array{item: \MarkupCarve\Carve\Import\HtmlNode, label: string|null, inline: bool}
     */
    private static function entry(HtmlNode $item, ?array $references, ImportContext $context): array
    {
        $label = $item->attr('data-carve-footnote-label');
        $inline = $item->has('data-carve-inline-footnote');
        $fault = $inline ? self::inlineFault($item, $references !== null) : null;
        if ($fault !== null) {
            $context->ignoredCarrier($item, 'data-carve-inline-footnote', $fault);
        }
        if ($label !== null && ($label === '' || Chars::fold($label) !== $label || $inline)) {
            $reason = $inline ? 'the note is also an inline footnote' : 'the key is not folded';
            $context->ignoredCarrier($item, 'data-carve-footnote-label', $reason);

            return ['item' => $item, 'label' => null, 'inline' => false];
        }
        // C2-H-186: a reference that carries another key makes the carriers of both disagree, and neither is read.
        foreach ($references ?? [] as $key) {
            if ($label !== null && $key !== null && $key !== $label) {
                $context->ignoredCarrier($item, 'data-carve-footnote-label', 'a reference to the note carries another key');

                return ['item' => $item, 'label' => null, 'inline' => false];
            }
        }

        return ['item' => $item, 'label' => $label, 'inline' => $inline && $fault === null];
    }

    private static function inlineFault(HtmlNode $item, bool $referenced): ?string
    {
        if ($item->has('data-carve-footnote-label')) {
            return 'the note also carries a footnote key';
        }
        if (!$referenced) {
            return 'no reference points to the note';
        }
        $blocks = array_values(array_filter($item->children, static fn (HtmlNode $n): bool => !$n->isBlank()));
        $single = count($blocks) <= 1 && ($blocks === [] || $blocks[0]->isElement('p'));

        return $single ? null : 'the note holds more than one paragraph';
    }
}
