<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use Closure;
use WeakMap;

/**
 * C2-M-122 to C2-M-124: the page pass of the `word` and `google-docs` adapters, which reads CSS page breaks as page
 * breaks.
 *
 * @internal
 */
final class PageBreaks
{
    /**
     * Read as a part of their parent, so no thematic break stands beside them.
     *
     * @var array<string>
     */
    private const PARTS = ['li', 'dt', 'dd', 'caption', 'figcaption', 'summary', 'legend', 'html', 'body', 'head'];

    /**
     * @var array<string>
     */
    private const FLOW = ['html', 'body', 'div', 'section', 'aside', 'blockquote', 'li', 'dd'];

    /**
     * @var array<string>
     */
    private const LISTS = ['ul', 'ol', 'menu', 'dl'];

    /**
     * @var array<string>
     */
    private const LAYOUT = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'div', 'section', 'aside',
        'span', 'b', 'strong', 'i', 'em', 'u',
    ];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, \MarkupCarve\Carve\Import\PageContent>
     */
    private WeakMap $contents;

    /**
     * C2-M-123: the headings whose break stands in front of the section they open.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, true>
     */
    private WeakMap $openers;

    private readonly PageBreakStyles $styles;

    /**
     * @param \Closure(\MarkupCarve\Carve\Import\HtmlNode): bool $leaves Names the paragraphs that become list items after
     *     this pass, where no snippet carrier is read.
     */
    public function __construct(private readonly Closure $leaves)
    {
        $this->styles = new PageBreakStyles();
        $this->contents = new WeakMap();
        $this->openers = new WeakMap();
    }

    public function apply(HtmlNode $root): void
    {
        if ($this->declares($root)) {
            $this->flow($root);
        }
    }

    private function declares(HtmlNode $root): bool
    {
        $pending = $root->children;
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!$node->isElement()) {
                continue;
            }
            if ($this->styles->of($node) !== null) {
                return true;
            }
            array_push($pending, ...$node->children);
        }

        return false;
    }

    private function contentOf(HtmlNode $node): PageContent
    {
        return $this->contents[$node] ??= $this->readContent($node);
    }

    private function readContent(HtmlNode $node): PageContent
    {
        if ($node->has('id') || $node->has('name') || $this->isSnippetUse($node)) {
            return PageContent::Filled;
        }
        if ($node->name === 'br') {
            return $this->styles->of($node) === null ? PageContent::Filled : PageContent::Breaks;
        }
        if (!in_array($node->name, self::LAYOUT, true) && !in_array(Elements::treatment($node), ['div', 'span'], true)) {
            return PageContent::Filled;
        }
        $held = $this->heldBy($node);

        return $held === PageContent::Blank && $this->styles->of($node) !== null ? PageContent::Breaks : $held;
    }

    /**
     * Whether an element carries a snippet use of the mode read where it stands. A repeated ordinal is not looked at: the
     * reader keeps the element and reports it.
     */
    private function isSnippetUse(HtmlNode $node): bool
    {
        $value = $node->attr('data-carve-snippet');
        if ($value === null) {
            return false;
        }
        $mode = (new SnippetCarrier($value))->mode;

        return $node->name === 'p' ? $mode === 'block' && !($this->leaves)($node) : $mode === 'inline' && !Elements::isBlock($node);
    }

    private function heldBy(HtmlNode $node): PageContent
    {
        $result = PageContent::Blank;
        foreach ($node->children as $child) {
            if ($child->isBlank() || $child->isComment()) {
                continue;
            }
            $inner = $child->isElement() ? $this->contentOf($child) : PageContent::Filled;
            if ($inner === PageContent::Filled) {
                return $inner;
            }
            if ($inner === PageContent::Breaks) {
                $result = $inner;
            }
        }

        return $result;
    }

    private function flow(HtmlNode $parent): void
    {
        $output = new PageBreakFlow();
        foreach ($parent->children as $child) {
            if ($child->isElement()) {
                $this->place($child, $output);
            } else {
                $output->add($child);
            }
        }
        $output->writeTo($parent);
    }

    /**
     * Writes what stands in the place of a child of a flow.
     */
    private function place(HtmlNode $node, PageBreakFlow $output): void
    {
        $content = $this->contentOf($node);
        if ($content === PageContent::Breaks) {
            $this->leavings($node, $output);

            return;
        }
        $opens = $content === PageContent::Filled && $this->opensWithBreak($node);
        if ($content === PageContent::Filled) {
            $this->enter($node);
        }
        $part = in_array($node->name, self::PARTS, true) || Elements::treatment($node) === 'drop';
        $style = $part ? null : $this->styles->of($node);
        $style?->takeOut($node);
        if ($style !== null && $node->name === 'hr') {
            $output->mark($node, $style);

            return;
        }
        if ($opens || ($style?->before === true && !isset($this->openers[$node]))) {
            $output->before();
        }
        $output->add($node);
        if ($style?->after === true) {
            $output->after();
        }
    }

    /**
     * The breaks and comments an empty element leaves in its place.
     */
    private function leavings(HtmlNode $node, PageBreakFlow $output): void
    {
        $style = $this->styles->of($node);
        if ($style?->before === true) {
            $output->before();
        }
        foreach ($node->children as $child) {
            if ($child->isElement()) {
                $this->leavings($child, $output);
            } elseif ($child->isComment()) {
                $output->add($child);
            }
        }
        if ($style?->after === true) {
            $output->after();
        }
    }

    /**
     * C2-M-123: whether the heading that opens a section (C2-M-026) has a break in front, which the section takes.
     */
    private function opensWithBreak(HtmlNode $node): bool
    {
        if (!$node->isElement('section') || Notes::isSection($node)) {
            return false;
        }
        $heading = BlockReader::sectionHeading($node)[0] ?? null;
        if (
            $heading === null || $this->contentOf($heading) === PageContent::Breaks
            || $this->styles->of($heading)?->before !== true
        ) {
            return false;
        }
        $this->openers[$heading] = true;

        return true;
    }

    /**
     * C2-M-123: the flows below a child of a flow.
     */
    private function enter(HtmlNode $node): void
    {
        if (!in_array($node->name, self::LISTS, true)) {
            if ($this->isFlow($node)) {
                $this->flow($node);
            }

            return;
        }
        foreach ($node->elements() as $child) {
            if ($child->name === ($node->name === 'dl' ? 'dd' : 'li')) {
                $this->flow($child);
            } elseif ($node->name === 'dl' && $child->name === 'div') {
                array_map($this->flow(...), array_filter($child->elements(), static fn (HtmlNode $part): bool => $part->name === 'dd'));
            }
        }
    }

    private function isFlow(HtmlNode $node): bool
    {
        if ($node->name === 'div' && ($node->attr('role') === 'heading' || $node->has('data-carve-line-block'))) {
            return false;
        }

        return in_array($node->name, self::FLOW, true) || Elements::treatment($node) === 'div';
    }
}
