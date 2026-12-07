<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\Tables;

/**
 * Blocks: the flow of C2-M-011 to C2-M-013, the block elements (C2-M-023 to C2-M-030), the conventions of C2-M-035 on
 * blocks, and the elements without a counterpart read as divs (C2-M-056 to C2-M-060).
 *
 * @internal
 */
final class BlockReader
{
    /**
     * The `labels` key of the name a renderer gives each group kind (C2-H-125).
     *
     * @var array<string, string>
     */
    private const GROUP_LABEL_KEYS = ['tabs' => 'tabsGroup', 'code-group' => 'codeGroup'];

    public readonly InlineReader $inline;

    public readonly ListReader $lists;

    private ?TableReader $tables = null;

    private ImportContext $context;

    public function __construct(InlineReader $inline)
    {
        $this->inline = $inline;
        $this->context = $inline->context;
        $this->lists = new ListReader($this);
    }

    private function tables(): TableReader
    {
        return $this->tables ??= new TableReader($this);
    }

    /**
     * C2-M-012, C2-M-013: the blocks of a flow; a run of text and inline elements is one paragraph.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\HtmlNode $host
     * @param bool $top Read the children of the document, where templates stand (C2-H-187).
     * @param bool $bare Set when a run of the flow reads as a paragraph (C2-H-186).
     *
     * @return array<array<string, mixed>>
     */
    public function flow(array $nodes, HtmlNode $host, bool $top = false, bool &$bare = false): array
    {
        $out = [];
        $run = [];
        foreach ($nodes as $node) {
            if (self::isPhrasing($node)) {
                $run[] = $node;

                continue;
            }
            array_push($out, ...$this->run($run, $host, $top, $bare));
            $run = [];
            array_push($out, ...($top ? $this->documentChild($node) : $this->block($node)));
        }

        return array_merge($out, $this->run($run, $host, $top, $bare));
    }

    private static function isPhrasing(HtmlNode $node): bool
    {
        return $node->isText() || $node->isComment() || ($node->isElement() && !Elements::isBlock($node));
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $run
     * @param \MarkupCarve\Carve\Import\HtmlNode $host
     * @param bool $top
     * @param bool $bare
     *
     * @return array<array<string, mixed>>
     */
    private function run(array $run, HtmlNode $host, bool $top, bool &$bare): array
    {
        $solid = array_values(array_filter($run, static fn (HtmlNode $n): bool => !$n->isBlank()));
        if ($solid === []) {
            return [];
        }
        $raw = true;
        foreach ($solid as $node) {
            $raw = $raw && Elements::isRaw($node);
        }
        if ($raw || Elements::isImageRun($solid)) {
            $out = [];
            foreach ($solid as $node) {
                array_push($out, ...($top ? $this->documentChild($node) : $this->block($node)));
            }

            return $out;
        }
        $inline = [];
        $dropped = [];
        foreach ($run as $i => $node) {
            $part = $this->inline->inline($node);
            if ($part === []) {
                $dropped[$i] = true;
            }
            array_push($inline, ...$part);
        }
        $children = Whitespace::edges(
            Whitespace::breaks(Whitespace::coalesce($inline), $host, $this->context, $run, $dropped),
            $host,
            $this->context,
            $run,
        );

        if ($children === []) {
            return [];
        }
        $bare = true;

        return [self::paragraph($children)];
    }

    /**
     * C2-B-197: a block image is one line, so neither a shortcut reference nor an image whose alt text wraps is one.
     *
     * @param array<array<string, mixed>> $children
     */
    private static function isBlockImage(array $children): bool
    {
        $only = count($children) === 1 ? $children[0] : null;

        return $only !== null && $only['type'] === 'image' && ($only['refForm'] ?? null) !== 'shortcut' && !self::altWraps($only);
    }

    /**
     * @param array<string, mixed> $image
     */
    private static function altWraps(array $image): bool
    {
        return is_string($image['alt'] ?? null) && str_contains($image['alt'], "\n");
    }

    /**
     * C2-M-023, C2-A-184: a paragraph of one display formula has the role `math`.
     *
     * @param array<array<string, mixed>> $children
     *
     * @return array<string, mixed>
     */
    public static function paragraph(array $children): array
    {
        $only = count($children) === 1 ? $children[0] : null;
        // C2-M-013: transparent inline carriers can leave one image in a flow paragraph.
        if (self::isBlockImage($children)) {
            return ['type' => 'paragraph', 'role' => 'image', 'children' => $children];
        }
        // C2-B-198: a math block is one display math line, so a formula with a line break stays a plain paragraph.
        $oneLine = is_string($only['value'] ?? null) && strpbrk($only['value'], "\n\r") === false;
        if ($only !== null && $only['type'] === 'math' && $only['display'] && $oneLine) {
            return ['type' => 'paragraph', 'role' => 'math', 'children' => $children];
        }

        return ['type' => 'paragraph', 'children' => Whitespace::coalesce($children)];
    }

    /**
     * The children of the document, and of a section a render opened in it (C2-H-026), where templates stand.
     *
     * @return array<array<string, mixed>>
     */
    public function documentChild(HtmlNode $node): array
    {
        if (!$node->isElement()) {
            return $this->block($node);
        }
        if ($node->name === 'template' && $this->context->templates->offsetExists($node)) {
            return $this->context->templates[$node];
        }
        if ($node->name === 'section' && !$node->foreign) {
            return $this->section($node, true);
        }
        if ($node->name === 'html' || $node->name === 'body') {
            $this->wrapperAttributes($node);

            return $this->flow($node->children, $node, true);
        }

        return $this->block($node);
    }

    /**
     * C2-M-004: of `<html>` and `<body>` only `lang` and `dir` reach the document node.
     */
    private function wrapperAttributes(HtmlNode $node): void
    {
        foreach ($node->attrs as $name => $value) {
            $name = (string)$name;
            if ($name !== 'lang' && $name !== 'dir' && Attrs::dropped($name, $value) === null) {
                $this->context->report($node, 'import-attribute-dropped', 'Attribute ' . $name . ' of ' . $node->name . ' dropped');
            }
        }
    }

    /**
     * @return array<array<string, mixed>>
     */
    public function blocks(HtmlNode $node): array
    {
        return $this->flow($node->children, $node);
    }

    /**
     * @return array<array<string, mixed>>
     */
    public function block(HtmlNode $node): array
    {
        if ($node->isText()) {
            if ($node->isBlank()) {
                return [];
            }
            $children = Whitespace::edges(Whitespace::breaks(Whitespace::soft($node->name), $node, $this->context), $node, $this->context);

            return [self::paragraph($children)];
        }
        if ($node->isComment()) {
            return Elements::keepsRaw($node, $this->context) ? [self::rawBlock($node)] : [];
        }
        if ($node->isElement()) {
            return $this->element($node);
        }
        $this->context->report($node, 'import-element-dropped', 'Doctype dropped');

        return [];
    }

    /**
     * C2-M-065: a raw block value ends with a line feed (C2-A-045).
     *
     * @return array<string, mixed>
     */
    private static function rawBlock(HtmlNode $node): array
    {
        $value = Elements::outer($node);

        return ['type' => 'raw_block', 'format' => 'html', 'value' => str_ends_with($value, "\n") ? $value : $value . "\n"];
    }

    /**
     * @return array<array<string, mixed>>
     */
    private function element(HtmlNode $node): array
    {
        $use = Snippets::block($node, $this->context);
        if ($use !== null) {
            return $use;
        }
        $treated = $this->treated($node);
        if ($treated !== null) {
            return $treated;
        }
        $simple = $this->simple($node);
        if ($simple !== null) {
            return $simple;
        }

        return match ($node->name) {
            'ul', 'ol', 'menu' => $this->lists->list($node),
            'dl' => $this->lists->definitionList($node),
            'pre' => [$this->pre($node)],
            'table' => [$this->tables()->table($node)],
            'figure' => [$this->figure($node)],
            'div' => [$this->container($node)],
            default => $this->fallback($node),
        };
    }

    /**
     * C2-M-056, C2-M-058: the treatment of an element among blocks, before its row reads it.
     *
     * @return array<array<string, mixed>>|null
     */
    private function treated(HtmlNode $node): ?array
    {
        $kind = Elements::treatment($node);
        if ($kind === 'drop') {
            // C2-M-005: only a parser-implied empty head is no source fact.
            if ($node->name !== 'head' || $node->sourceStart >= 0 || $node->children !== [] || $node->attrs !== []) {
                Elements::drop($node, $this->context);
            }

            return [];
        }
        if ($kind === 'raw' || Elements::isRawSpan($node)) {
            $carrier = Templates::carrierOf($node);
            if ($carrier !== null) {
                $this->context->ignoredCarrier($node, $carrier, 'a template is read only at the top level of the flow');
            }

            return Elements::keepsRaw($node, $this->context) ? [self::rawBlock($node)] : [];
        }
        if ($kind === 'unwrap' || Elements::isOrphan($node)) {
            if ($node->name !== 'html' && $node->name !== 'body') {
                $this->context->report($node, 'import-element-mapped', 'HTML ' . $node->name . ' unwrapped');
            }

            return $this->blocks($node);
        }
        if ($kind !== 'div') {
            return null;
        }
        $this->context->report($node, 'import-element-mapped', 'HTML ' . $node->name . ' read as a div');

        return [['type' => 'div', 'children' => $this->divChildren($node)] + Attrs::of($node, $this->context)];
    }

    /**
     * C2-M-059: the first `<summary>` of a `<details>` and the `<legend>` of a `<fieldset>` are its first paragraph.
     *
     * @return array<array<string, mixed>>
     */
    private function divChildren(HtmlNode $node): array
    {
        $lead = ['details' => 'summary', 'fieldset' => 'legend'][$node->name] ?? null;
        $first = $lead === null ? null : $node->firstElement($lead);
        if ($first === null) {
            return $this->blocks($node);
        }
        $rest = array_values(array_filter($node->children, static fn (HtmlNode $n): bool => $n !== $first));
        $title = Whitespace::edges($this->inline->children($first), $first, $this->context);

        return array_merge($title === [] ? [] : [self::paragraph($title)], $this->flow($rest, $node));
    }

    /**
     * @return array<array<string, mixed>>|null
     */
    private function simple(HtmlNode $node): ?array
    {
        return match ($node->name) {
            'p' => $this->withContent($this->paragraphElement($node), $node),
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => $this->withContent($this->heading($node, (int)$node->name[1]), $node),
            'hr' => [['type' => 'thematic_break'] + Attrs::of($node, $this->context)],
            'blockquote' => [['type' => 'block_quote', 'children' => $this->blocks($node)] + Attrs::of($node, $this->context)],
            'section' => $this->section($node, false),
            'aside' => $this->admonition($node),
            default => null,
        };
    }

    /**
     * C2-M-069: a paragraph, heading or term with no content is dropped; a drop that loses an attribute is reported.
     *
     * @param array<string, mixed> $block
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     *
     * @return array<array<string, mixed>>
     */
    public function withContent(array $block, HtmlNode $node): array
    {
        if ($block['children'] !== []) {
            return [$block];
        }
        if (isset($block['attrs']) || isset($block['lang']) || isset($block['dir'])) {
            $this->context->report($node, 'import-structure-repaired', 'Empty HTML ' . $node->name . ' with attributes dropped');
        }

        return [];
    }

    /**
     * C2-M-023, C2-M-075: a `<p>`; one whose only content is one image is an image paragraph (C2-H-020).
     *
     * @return array<string, mixed>
     */
    private function paragraphElement(HtmlNode $node): array
    {
        $children = $this->inline->children($node);

        return self::paragraph($children) + Attrs::of($node, $this->context, [], true);
    }

    /**
     * C2-M-024, C2-M-025: a heading, its level above six, and its id.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param int $level
     * @param array{0: string|null}|null $id The id the section decided, or null to read the element's own.
     *
     * @return array<string, mixed>
     */
    private function heading(HtmlNode $node, int $level, ?array $id = null): array
    {
        [$authored] = $id ?? $this->headingId($node);
        $omit = $level > 6 ? ['id', 'role', 'aria-level'] : ['id'];
        $omit[] = 'data-carve-source-level';
        $level = $this->sourceLevel($node, $level);
        $mapped = Attrs::of($node, $this->context, $omit, true);
        if ($authored !== null) {
            $mapped['attrs'] = ['id' => $authored] + J::attrs($mapped);
        }

        return ['type' => 'heading', 'level' => $level, 'children' => $this->inline->children($node)] + $mapped;
    }

    /**
     * C2-H-186, C2-H-208: `data-carve-source-level`, the level of a heading before `headingShift`.
     */
    private function sourceLevel(HtmlNode $node, int $level): int
    {
        $value = $node->attr('data-carve-source-level');
        if ($value === null) {
            return $level;
        }
        if (preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
            $this->context->ignoredCarrier($node, 'data-carve-source-level', 'the value is no decimal level');

            return $level;
        }
        if (strlen($value) > strlen((string)$level) || (int)$value >= $level) {
            $this->context->ignoredCarrier($node, 'data-carve-source-level', 'the value is not below the level of the element');

            return $level;
        }

        return (int)$value;
    }

    /**
     * C2-H-186: `data-carve-explicit-id` and `data-carve-generated-id`.
     *
     * @return array{0: string|null}
     */
    private function headingId(HtmlNode $node): array
    {
        $id = $node->attr('id');
        $explicit = $node->has('data-carve-explicit-id');
        $generated = $node->has('data-carve-generated-id');
        if ($explicit && $generated) {
            $this->context->ignoredCarrier($node, 'data-carve-explicit-id', 'an id is authored or generated, not both');
            $this->context->ignoredCarrier($node, 'data-carve-generated-id', 'an id is authored or generated, not both');

            return [$this->authoredId($node, $id)];
        }
        if (($explicit || $generated) && ($id === null || $id === '')) {
            $name = $explicit ? 'data-carve-explicit-id' : 'data-carve-generated-id';
            $this->context->ignoredCarrier($node, $name, 'the element has no id');

            return [null];
        }

        return [$generated ? null : $this->authoredId($node, $id)];
    }

    private function authoredId(HtmlNode $node, ?string $id): ?string
    {
        return $id === null ? null : Attrs::oneLine($node, 'id', $id, $this->context);
    }

    public static function headingLevel(HtmlNode $node): ?int
    {
        if (!$node->foreign && preg_match('/\Ah[1-6]\z/', $node->name) === 1) {
            return (int)$node->name[1];
        }
        if (!$node->isElement('div') || $node->attr('role') !== 'heading') {
            return null;
        }
        $level = TableReader::htmlInteger($node->attr('aria-level'));

        return $level !== null && $level > 6 ? $level : null;
    }

    /**
     * C2-M-026 to C2-M-028, C2-M-061: a section a render opens at a heading, a footnote section, or a div.
     *
     * @return array<array<string, mixed>>
     */
    private function section(HtmlNode $node, bool $top): array
    {
        if (Notes::isSection($node)) {
            return $this->footnoteSection($node);
        }
        $marked = Notes::hasMarker($node);
        $opening = self::sectionHeading($node);
        if ($opening === null) {
            foreach (['data-carve-explicit-id', 'data-carve-generated-id'] as $name) {
                if ($node->has($name)) {
                    $this->context->ignoredCarrier($node, $name, 'the section opens with no heading');
                }
            }
            if ($marked) {
                return $this->ordinaryMarkedSection($node, $top);
            }
            $this->context->report($node, 'import-element-mapped', 'HTML section without a heading read as a div');

            return [['type' => 'div', 'children' => $this->blocks($node)] + Attrs::of($node, $this->context)];
        }
        [$first, $level, $at] = $opening;
        $this->sectionAttributes($node, !$top);
        $heading = $this->heading($first, $level, $this->sectionId($node, $first));

        return array_merge([$heading], $this->flow(array_slice($node->children, $at + 1), $node, $top));
    }

    /**
     * The heading a section opens at, its level and its index, so it reads back as the heading and its blocks.
     *
     * @return array{0: \MarkupCarve\Carve\Import\HtmlNode, 1: int, 2: int}|null
     */
    private static function sectionHeading(HtmlNode $node): ?array
    {
        $first = $node->elements()[0] ?? null;
        $level = $first === null ? null : self::headingLevel($first);
        if ($first === null || $level === null) {
            return null;
        }
        $at = (int)array_search($first, $node->children, true);
        foreach (array_slice($node->children, 0, $at) as $before) {
            if (!$before->isBlank()) {
                return null;
            }
        }

        return [$first, $level, $at];
    }

    /**
     * A marked section without a first ordered list reads as ordinary content (carve#7060).
     *
     * @return array<array<string, mixed>>
     */
    private function ordinaryMarkedSection(HtmlNode $node, bool $top): array
    {
        $omit = $node->attr('role') === 'doc-endnotes' ? ['role'] : [];
        $mapped = Attrs::withoutClasses(Attrs::of($node, $this->context, $omit), ['footnotes']);
        if ($mapped !== []) {
            return [['type' => 'div', 'children' => $this->blocks($node)] + $mapped];
        }

        return $this->flow($node->children, $node, $top);
    }

    /**
     * C2-M-027: a render writes no attribute but the id on the section it opens at a heading.
     */
    private function sectionAttributes(HtmlNode $node, bool $snippetAlreadyReported): void
    {
        foreach ($node->attrs as $name => $value) {
            $name = (string)$name;
            if (
                $name === 'id' || $name === 'data-carve-explicit-id' || $name === 'data-carve-generated-id'
                || $name === 'data-carve-src' || Attrs::dropped($name, $value) !== null
            ) {
                continue;
            }
            if (Attrs::isCarrier($name)) {
                if ($name !== 'data-carve-snippet' || !$snippetAlreadyReported) {
                    $this->context->ignoredCarrier($node, $name, 'a section reads only the id carriers');
                }

                continue;
            }
            $this->context->report($node, 'import-attribute-dropped', 'Attribute ' . $name . ' of a section dropped');
        }
    }

    /**
     * C2-M-026: the id of the section is the heading's, unless the heading carries an id of its own that differs.
     *
     * @return array{0: string|null}|null
     */
    private function sectionId(HtmlNode $node, HtmlNode $first): ?array
    {
        $own = $first->attr('id');
        $outer = $node->attr('id');
        if ($own === null || $own === '') {
            return $this->headingId($node);
        }
        if ($outer !== null && $outer !== $own) {
            $message = 'Attribute id of a section dropped: its heading carries the id ' . $own;
            $this->context->report($node, 'import-attribute-dropped', $message);
        }

        return null;
    }

    /**
     * C2-M-061, C2-M-064: the notes of the footnote section; a section with a title, a label or blocks after it gives a
     * `footnotes` directive at its place. Ordinary blocks around the note list stay at the section's place (carve#7327).
     *
     * @return array<array<string, mixed>>
     */
    private function footnoteSection(HtmlNode $node): array
    {
        $ordered = $node->firstElement('ol');
        if ($ordered === null) {
            return [];
        }
        foreach ($ordered->elements() as $item) {
            if ($item->name !== 'li') {
                continue;
            }
            $id = $item->attr('id');
            if ($id === null || $id === '') {
                $this->context->report($item, 'import-structure-repaired', 'Footnote has no id');

                continue;
            }
            $note = $this->context->notes[$id] ?? null;
            if ($note !== null && $note->inline) {
                continue;
            }
            $key = $note->label ?? InlineCarriers::footnoteKey($id);
            $note = ['type' => 'footnote', 'key' => $key, 'namespace' => 'footnote'];
            $this->context->footnotes[] = $note + ['children' => $this->blocks($item)];
        }
        $parts = $this->titled($node);
        $index = (int)array_search($ordered, $parts['rest'], true);
        $before = array_slice($parts['rest'], 0, $index);
        // The renderer's rule immediately before the list is structural. Check the original order before discarding
        // pre-list headings, so a break separated from the list by a heading remains ordinary content.
        $separator = count($before) - 1;
        while ($separator >= 0 && $before[$separator]->isBlank()) {
            $separator--;
        }
        if ($separator >= 0 && $before[$separator]->isElement('hr') && $before[$separator]->attrs === []) {
            array_splice($before, $separator, 1);
        }
        $visible = array_values(array_filter(
            $before,
            static fn (HtmlNode $child): bool => !$child->isElement() || self::headingLevel($child) === null,
        ));

        return array_merge(
            $this->flow($visible, $node),
            $this->notesDirective($node, $parts),
            $this->flow(array_slice($parts['rest'], $index + 1), $node),
        );
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array{title?: array<array<string, mixed>>, groupLabel?: string, rest: array<\MarkupCarve\Carve\Import\HtmlNode>} $parts
     *
     * @return array<array<string, mixed>>
     */
    private function notesDirective(HtmlNode $node, array $parts): array
    {
        $behind = $this->placement($node);
        // C2-H-158, C2-M-082: only a top-level directive places the section, so a nested one moves to the end, reported.
        if ($behind === null) {
            $this->context->report($node, 'import-structure-repaired', 'Nested footnote section moved to the end of the document');

            return [];
        }
        if (!isset($parts['title']) && !isset($parts['groupLabel']) && !$behind) {
            return [];
        }
        unset($parts['rest']);

        return [['type' => 'directive', 'kind' => 'footnotes', 'children' => []] + $parts];
    }

    /**
     * Whether blocks stand behind a top-level section, or null when it is nested. A section opened at a heading reads
     * back as top-level blocks (C2-H-026), so a footnote section in one is top-level too.
     */
    private function placement(HtmlNode $node): ?bool
    {
        $current = $node;
        $behind = false;
        while ($current->parent !== null) {
            $parent = $current->parent;
            $behind = $behind || $this->blocksBehind($current, $parent->children);
            if ($parent->kind === HtmlNode::ROOT || $parent->isElement('body')) {
                return $behind;
            }
            if (!$parent->isElement('section') || Notes::isSection($parent) || self::sectionHeading($parent) === null) {
                return null;
            }
            $current = $parent;
        }

        return $behind;
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $siblings
     */
    private function blocksBehind(HtmlNode $node, array $siblings): bool
    {
        foreach (array_slice($siblings, (int)array_search($node, $siblings, true) + 1) as $sibling) {
            if ($sibling->isBlank()) {
                continue;
            }
            // A later untitled note section contributes definitions, not a block after this placement point.
            if (Notes::isSection($sibling)) {
                $later = $this->titled($sibling);
                if (!isset($later['title']) && !isset($later['groupLabel'])) {
                    continue;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * C2-H-154: `<p class="admonition-title">` and `<p class="div-label">` lead the body of a div or admonition.
     *
     * @return array{title?: array<array<string, mixed>>, groupLabel?: string, rest: array<\MarkupCarve\Carve\Import\HtmlNode>}
     */
    private function titled(HtmlNode $node): array
    {
        $nodes = $node->children;
        $count = count($nodes);
        $index = 0;
        $out = [];
        foreach (['admonition-title' => 'title', 'div-label' => 'groupLabel'] as $class => $field) {
            while ($index < $count && $nodes[$index]->isBlank()) {
                $index++;
            }
            $candidate = $nodes[$index] ?? null;
            if ($candidate === null || !$candidate->isElement('p') || $candidate->attr('class') !== $class) {
                continue;
            }
            $index++;
            $out[$field] = $field === 'title' ? $this->inline->children($candidate) : $candidate->plain();
        }
        $out['rest'] = array_slice($nodes, $index);

        return $out;
    }

    /**
     * C2-M-035, C2-M-060: an admonition, or a div.
     *
     * @return array<array<string, mixed>>
     */
    private function admonition(HtmlNode $node): array
    {
        $classes = $node->classes();
        $kind = $classes[1] ?? '';
        if (($classes[0] ?? null) !== 'admonition' || (Tables::DIV_NAME_KINDS[$kind] ?? null) !== 'admonition') {
            return [$this->container($node)];
        }
        $parts = $this->titled($node);
        $rest = $parts['rest'];
        unset($parts['rest']);
        $generated = $this->context->labels['admonition' . ucfirst($kind)] ?? null;
        $omit = $node->attr('aria-label') === $generated ? ['aria-label', 'aria-labelledby'] : ['aria-labelledby'];
        $mapped = Attrs::withoutKeys(Attrs::withoutClasses(Attrs::of($node, $this->context), ['admonition', $kind]), $omit);

        return [['type' => 'admonition', 'kind' => $kind] + $parts + ['children' => $this->flow($rest, $node)] + $mapped];
    }

    /**
     * C2-M-024, C2-M-029, C2-H-186: a `<div>`: a heading, a line block, a directive or a div.
     *
     * @return array<string, mixed>
     */
    private function container(HtmlNode $node): array
    {
        $level = self::headingLevel($node);
        if ($level !== null) {
            return $this->heading($node, $level);
        }
        if ($node->has('data-carve-line-block')) {
            $fault = self::lineBlockFault($node);
            if ($fault === null) {
                return $this->lineBlock($node);
            }
            $this->context->ignoredCarrier($node, 'data-carve-line-block', $fault);
        }
        $first = $node->classes()[0] ?? '';
        if (str_starts_with($first, 'ext-') && LineShapes::isLeafName(substr($first, 4)) && self::onlyInlineContent($node)) {
            return ['type' => 'leaf_extension', 'name' => substr($first, 4), 'children' => $this->inline->children($node)]
                + Attrs::withoutClasses(Attrs::of($node, $this->context), [$first]);
        }
        if ($node->has('data-carve-div') && count($node->attrs) > 1) {
            $this->context->ignoredCarrier($node, 'data-carve-div', 'the div carries other attributes');
        }
        $parts = $this->titled($node);
        $rest = $parts['rest'];
        unset($parts['rest']);
        $mapped = $this->withoutGeneratedName(Attrs::of($node, $this->context, [], true));
        $kind = J::classes(J::attrs($mapped))[0] ?? '';
        if ((Tables::DIV_NAME_KINDS[$kind] ?? null) === 'directive') {
            return ['type' => 'directive', 'kind' => $kind] + $parts + ['children' => $this->flow($rest, $node)]
                + Attrs::withoutClasses($mapped, [$kind]);
        }

        return ['type' => 'div'] + $parts + ['children' => $this->flow($rest, $node)] + $mapped;
    }

    /**
     * C2-M-101: the `aria-label` of a tabs or code group that equals its `labels` string is the renderer's, not an
     * attribute (carve-js#5827).
     *
     * @param array<string, mixed> $mapped
     *
     * @return array<string, mixed>
     */
    private function withoutGeneratedName(array $mapped): array
    {
        $attrs = J::attrs($mapped);
        $key = self::GROUP_LABEL_KEYS[J::classes($attrs)[0] ?? ''] ?? null;
        if ($key === null) {
            return $mapped;
        }
        $label = $this->context->labels[$key] ?? null;
        foreach (J::pairs($attrs) as [$name, $value]) {
            if ($name === 'aria-label' && $value === $label) {
                return Attrs::withoutKeys($mapped, ['aria-label']);
            }
        }

        return $mapped;
    }

    /**
     * C2-H-218: a leaf extension's div holds its label, inline content only.
     */
    private static function onlyInlineContent(HtmlNode $node): bool
    {
        foreach ($node->children as $child) {
            if ($child->isElement() && (Elements::isBlock($child) || !self::onlyInlineContent($child))) {
                return false;
            }
        }

        return true;
    }

    private static function lineBlockFault(HtmlNode $node): ?string
    {
        if ($node->has('data-carve-div')) {
            return 'the element is also a div';
        }
        if (!in_array('line-block', $node->classes(), true)) {
            return 'the element lacks the class line-block';
        }
        foreach ($node->children as $child) {
            if (!$child->isBlank() && !$child->isElement('p')) {
                return 'the element holds more than paragraphs';
            }
        }

        return null;
    }

    /**
     * C2-H-043: one paragraph per stanza, a line per `<br>`, and the no-break spaces of the verse whitespace as spaces.
     * A `<br>` with only whitespace after it is the hard break of the stanza's last line; a line that is empty or ends
     * in a space or tab keeps the hard break its `<br>` stands for, as it cannot be written without it (C2-H-195 row 18).
     *
     * @return array<string, mixed>
     */
    private function lineBlock(HtmlNode $node): array
    {
        $lines = [];
        $this->context->splitLines = true;
        foreach ($node->elements() as $stanza) {
            if ($lines !== []) {
                $lines[] = ['type' => 'line', 'children' => []];
            }
            $pieces = [[]];
            $breaks = [];
            foreach ($stanza->children as $child) {
                if ($child->isElement('br')) {
                    $pieces[] = [];
                    $breaks[] = $child;
                } else {
                    $pieces[count($pieces) - 1][] = $child;
                }
            }
            array_push($lines, ...$this->stanzaLines($stanza, $pieces, $breaks));
        }
        $this->context->splitLines = false;

        return ['type' => 'line_block', 'children' => $lines] + Attrs::withoutClasses(Attrs::of($node, $this->context), ['line-block']);
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $stanza
     * @param array<array<\MarkupCarve\Carve\Import\HtmlNode>> $pieces The content before, between and after the `<br>`s.
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $breaks
     *
     * @return array<array<string, mixed>>
     */
    private function stanzaLines(HtmlNode $stanza, array $pieces, array $breaks): array
    {
        $lines = [];
        $end = count($pieces) - 1;
        $tail = null;
        foreach ($pieces as $i => $piece) {
            if ($i === $end && $tail === []) {
                break;
            }
            $parts = $this->lineInline($piece, $stanza, $i === 0, $i === $end, $i === $end ? $tail : null);
            $children = array_pop($parts);
            foreach ($parts as $part) {
                $lines[] = ['type' => 'line', 'children' => $part];
            }
            $deferred = [];
            if ($i === $end - 1) {
                // carve#6785, carve#7412: a `<br>` followed only by what imports to nothing is the last hard break.
                $mark = count($this->context->diagnostics);
                $tail = $this->importedTail($pieces[$end]);
                $deferred = array_splice($this->context->diagnostics, $mark);
            }
            if ($i === $end - 1 && $tail === [] || $i < $end && self::needsHardBreak($children)) {
                $children[] = ['type' => 'hard_break'] + Attrs::of($breaks[$i], $this->context);
            } elseif (isset($breaks[$i])) {
                Breaks::reportAttributes($breaks[$i], $this->context);
            }
            // The tail reports after its `<br>`, in document order.
            array_push($this->context->diagnostics, ...$deferred);
            $lines[] = ['type' => 'line', 'children' => $children];
        }

        return $lines;
    }

    /**
     * The import of each node after a stanza's last `<br>`, or `[]` when it is only whitespace and nodes that import
     * to nothing (C2-M-066); those still report their drop.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     *
     * @return array<int, array<array<string, mixed>>>
     */
    private function importedTail(array $nodes): array
    {
        $parts = [];
        $empty = true;
        foreach ($nodes as $i => $node) {
            $parts[$i] = $this->inline->inline($node);
            $empty = $empty && ($parts[$i] === [] || ($node->isBlank() && !str_contains($node->name, "\f")));
        }

        return $empty ? [] : $parts;
    }

    /**
     * @param array<array<string, mixed>> $children
     *
     * @return bool
     */
    private static function needsHardBreak(array $children): bool
    {
        if ($children === []) {
            return true;
        }
        $end = $children[count($children) - 1];

        return $end['type'] === 'text' && in_array(substr(J::str($end, 'value'), -1), [' ', "\t"], true);
    }

    /**
     * The lines of the content between two edges of a stanza. A line feed is read by C2-M-015 and C2-M-017 first: at the
     * stanza's edges it is C2-M-018, after a `<br>` it is the layout of a render, and inside the content it ends a line,
     * as the canonical source spells it (CC-2797, carve#7411).
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\HtmlNode $host
     * @param bool $stanzaStart
     * @param bool $stanzaEnd
     * @param array<int, array<array<string, mixed>>>|null $imported The nodes' import, when it has been read already.
     *
     * @return non-empty-array<array<array<string, mixed>>>
     */
    private function lineInline(array $nodes, HtmlNode $host, bool $stanzaStart, bool $stanzaEnd, ?array $imported = null): array
    {
        [$children, $dropped] = $this->sourcedInline($nodes, $imported);
        if (!$stanzaStart) {
            $this->dropRenderBreak($children, $host);
        }
        // C2-M-017: a line feed directly before a `<br>` is removed with the break, in the same report.
        if (!$stanzaEnd) {
            $children[] = ['type' => 'hard_break'];
        }
        $content = Whitespace::breaks($children, $host, $this->context, $nodes, $dropped, keepSources: true);
        if (!$stanzaEnd) {
            array_pop($content);
        }
        if ($stanzaStart) {
            $this->dropEdgeBreak($content, false, $host);
        }
        if ($stanzaEnd) {
            $this->dropEdgeBreak($content, true, $host);
        }
        // Counted after the line endings, which own the spaces around them (carve#7423), and before C2-M-111 reads
        // no-break spaces as spaces, which stay content.
        $end = $content[count($content) - 1] ?? null;
        $tail = $stanzaEnd && $end !== null && $end['type'] === 'text' ? self::trailingHorizontal(J::str($end, 'value')) : 0;
        $lines = $this->verseLines(Whitespace::withoutSources($content), $stanzaEnd, $host);
        if ($tail === 0) {
            return $lines;
        }
        $origin = $end['_htmlSource'] ?? null;
        $source = $origin instanceof InlineSource ? $origin->last : null;
        $source = $source instanceof HtmlNode ? $source : ($nodes[count($nodes) - 1] ?? $host);
        $last = count($lines) - 1;
        $lines[$last] = $this->trimStanzaEnd($lines[$last], $tail, $source);

        return $lines;
    }

    /**
     * The inline content of `$nodes` with the HTML node of each part, and the positions whose result was empty.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param array<int, array<array<string, mixed>>>|null $imported
     *
     * @return array{array<array<string, mixed>>, array<int, true>}
     */
    private function sourcedInline(array $nodes, ?array $imported): array
    {
        $children = [];
        $dropped = [];
        foreach ($nodes as $i => $node) {
            $part = Whitespace::withSource($imported[$i] ?? $this->inline->inline($node), $node);
            if ($part === []) {
                $dropped[$i] = true;
            }
            array_push($children, ...$part);
        }

        return [Whitespace::coalesce($children), $dropped];
    }

    /**
     * @param array<array<string, mixed>> $children
     * @param bool $stanzaEnd
     * @param \MarkupCarve\Carve\Import\HtmlNode $host
     *
     * @return non-empty-array<array<array<string, mixed>>>
     */
    private function verseLines(array $children, bool $stanzaEnd, HtmlNode $host): array
    {
        // carve#6785: a `<br>` at the end of an inline element that ends the stanza is the hard break of the last line.
        $final = $stanzaEnd && ($children[count($children) - 1]['type'] ?? null) === 'hard_break' ? array_pop($children) : null;
        $lines = [];
        foreach (InlineReader::partsAtBreaks($children) as ['children' => $part, 'end' => $end]) {
            $lead = true;
            $line = self::verseSpaces(Whitespace::coalesce($part), $lead);
            $lines[] = $end === null ? $line : $this->endLine($line, $end, $host);
        }
        if ($final !== null) {
            $lines[count($lines) - 1][] = $final;
        }

        return $lines;
    }

    /**
     * carve#7424, C2-H-195 row 17: a line that ends in spaces keeps the break of its line feed or `<br>`, and so does an
     * empty one its `<br>`.
     *
     * @param array<array<string, mixed>> $line
     * @param array<string, mixed> $end
     * @param \MarkupCarve\Carve\Import\HtmlNode $host
     *
     * @return array<array<string, mixed>>
     */
    private function endLine(array $line, array $end, HtmlNode $host): array
    {
        $needed = self::needsHardBreak($line);
        if ($end['type'] === 'soft_break') {
            if ($line !== [] && $needed) {
                $line[] = ['type' => 'hard_break'];
            }
        } elseif ($needed) {
            $line[] = $end;
        } else {
            Breaks::reportDropped($end, $host, $this->context);
        }

        return $line;
    }

    /**
     * C2-M-018, C2-M-020: a soft break at the start or the end of a line-block stanza, reported at the text node of its
     * line feed.
     *
     * @param array<array<string, mixed>> $children
     * @param bool $end
     * @param \MarkupCarve\Carve\Import\HtmlNode $fallback
     *
     * @return void
     */
    private function dropEdgeBreak(array &$children, bool $end, HtmlNode $fallback): void
    {
        $edge = $end ? ($children[count($children) - 1] ?? null) : ($children[0] ?? null);
        if ($edge === null || $edge['type'] !== 'soft_break') {
            return;
        }
        if ($end) {
            array_pop($children);
        } else {
            array_shift($children);
        }
        $source = Whitespace::sourceOf($edge, false) ?? $fallback;
        $this->context->report($source, 'import-whitespace-normalized', 'Whitespace at the edge of a block removed');
    }

    /**
     * C2-H-043: a render writes `<br>` and one line feed, which is removed silently. Further line feeds and the spaces
     * and tabs around them are removed by C2-M-017 and reported once (carve#7431).
     *
     * @param array<array<string, mixed>> $children
     * @param \MarkupCarve\Carve\Import\HtmlNode $fallback
     *
     * @return void
     */
    private function dropRenderBreak(array &$children, HtmlNode $fallback): void
    {
        $last = self::lastLeadingBreak($children);
        if ($last === -1) {
            return;
        }
        $run = array_splice($children, 0, $last + 1);
        $trimmed = self::trimLineStart($children);
        $changed = count($run) > 1 ? $run[0] : $trimmed;
        if ($changed === null) {
            return;
        }
        $source = Whitespace::sourceOf($changed, true) ?? $fallback;
        $this->context->report($source, 'import-whitespace-normalized', 'HTML whitespace around a line ending removed');
    }

    /**
     * The last soft break of the soft breaks, spaces and tabs that start the children, or -1.
     *
     * @param array<array<string, mixed>> $children
     *
     * @return int
     */
    private static function lastLeadingBreak(array $children): int
    {
        $last = -1;
        foreach ($children as $i => $child) {
            if ($child['type'] === 'soft_break') {
                $last = $i;
            } elseif ($child['type'] !== 'text' || ltrim(J::str($child, 'value'), " \t") !== '') {
                break;
            }
        }

        return $last;
    }

    /**
     * The text at the start of the children, when it loses spaces or tabs.
     *
     * @param array<array<string, mixed>> $children
     *
     * @return array<string, mixed>|null
     */
    private static function trimLineStart(array &$children): ?array
    {
        $first = $children[0] ?? null;
        if ($first === null || $first['type'] !== 'text') {
            return null;
        }
        $value = ltrim(J::str($first, 'value'), " \t");
        if ($value === $first['value']) {
            return null;
        }
        if ($value === '') {
            array_shift($children);
        } else {
            $children[0]['value'] = $value;
        }

        return $first;
    }

    private static function trailingHorizontal(string $value): int
    {
        return strlen($value) - strlen(rtrim($value, " \t"));
    }

    /**
     * C2-M-018, C2-M-020: the `$tail` spaces and tabs at the end of a line-block stanza go, reported at the text that
     * held them. A line block keeps U+000C and span edges.
     *
     * @param array<array<string, mixed>> $line
     * @param int $tail
     * @param \MarkupCarve\Carve\Import\HtmlNode $source
     *
     * @return array<array<string, mixed>>
     */
    private function trimStanzaEnd(array $line, int $tail, HtmlNode $source): array
    {
        $index = count($line) - 1;
        if ($index < 0 || $line[$index]['type'] !== 'text') {
            return $line;
        }
        $value = J::str($line[$index], 'value');
        $count = min($tail, self::trailingHorizontal($value));
        if ($count === 0) {
            return $line;
        }
        if ($count === strlen($value)) {
            array_pop($line);
        } else {
            $line[$index]['value'] = substr($value, 0, -$count);
        }
        $this->context->report($source, 'import-whitespace-normalized', 'Whitespace at the edge of a block removed');

        return $line;
    }

    /**
     * C2-H-043 read back: a no-break space run the renderer wrote for spaces is spaces again. The renderer writes a
     * run as `&nbsp;` only when it leads the line or covers two or more columns, and always takes the whole space and
     * tab run, so a lone interior no-break space or one next to a space or tab was authored and stays.
     *
     * @param array<array<string, mixed>> $nodes
     * @param bool $lead
     *
     * @return array<array<string, mixed>>
     */
    private static function verseSpaces(array $nodes, bool &$lead): array
    {
        foreach ($nodes as $k => $node) {
            if ($node['type'] === 'text') {
                $value = J::str($node, 'value');
                if (str_contains($value, "\u{00A0}")) {
                    $first = $lead;
                    $nodes[$k]['value'] = preg_replace_callback(
                        '/(?<![ \t\x{00A0}])\x{00A0}+(?![ \t\x{00A0}])/u',
                        static fn (array $m): string => $m[0][1] === 0 && $first || strlen($m[0][0]) > 2
                            ? str_repeat(' ', strlen($m[0][0]) >> 1) : $m[0][0],
                        $value,
                        flags: PREG_OFFSET_CAPTURE,
                    ) ?? $value;
                }
            } elseif (isset($node['children'])) {
                // An inline element's authored no-break space is not the line's renderer-written indent.
                $lead = false;
                $nodes[$k]['children'] = self::verseSpaces(J::nodes($node), $lead);
            }
            $lead = false;
        }

        return $nodes;
    }

    /**
     * C2-M-030: `<pre>` is a code block; `language-` gives the syntax; `data-carve-label` the label (C2-H-186).
     *
     * @return array<string, mixed>
     */
    private function pre(HtmlNode $node): array
    {
        $code = $node->firstElement('code');
        $classes = $code?->classes() ?? [];
        $language = null;
        foreach ($classes as $class) {
            if ($language === null && str_starts_with($class, 'language-')) {
                $language = substr($class, 9);
            }
        }
        $others = $code === null ? 0 : count(array_diff(array_keys($code->attrs), ['class']));
        if ($code !== null && ($others > 0 || count($classes) > ($language === null ? 0 : 1))) {
            $this->context->report($code, 'import-attribute-dropped', 'Code element attributes other than language dropped');
        }
        $value = '';
        foreach ($node->children as $child) {
            $text = Elements::codeValue($child, $this->context);
            if ($code === null || $child === $code) {
                $value .= $text;
            }
        }
        $out = ['type' => 'code_block', 'value' => $value !== '' && !str_ends_with($value, "\n") ? $value . "\n" : $value];
        if ($language !== null && $language !== '') {
            $out['syntax'] = $language;
        }
        $title = $node->attr('title');
        if ($title !== null) {
            $out['title'] = [['type' => 'text', 'value' => Attrs::oneLine($node, 'title', $title, $this->context)]];
        }
        $label = $this->codeLabel($node, $code);
        if ($label !== null) {
            $out['groupLabel'] = $label;
        }

        return $out + Attrs::of($node, $this->context, $title === null ? [] : ['title']);
    }

    private function codeLabel(HtmlNode $node, ?HtmlNode $code): ?string
    {
        $label = $node->attr('data-carve-label');
        if ($label === null) {
            return null;
        }
        $only = $code !== null && array_filter($node->children, static fn (HtmlNode $n): bool => $n !== $code) === [];
        if ($only && strpbrk($label, "]\n\r") === false) {
            return $label;
        }
        $reason = $only ? 'the value is no fence label' : 'the element holds more than its code';
        $this->context->ignoredCarrier($node, 'data-carve-label', $reason);

        return null;
    }

    /**
     * C2-M-042, C2-M-043, C2-H-199: a figure, a figure group and its panels.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<string> $drop
     *
     * @return array<string, mixed>
     */
    public function figure(HtmlNode $node, array $drop = []): array
    {
        $group = ($node->classes()[0] ?? null) === 'carve-figure-group';
        $caption = $node->firstElement('figcaption');
        $nodes = array_values(array_filter($node->children, static fn (HtmlNode $n): bool => $n !== $caption));
        if ($group) {
            $children = [];
            foreach ($nodes as $child) {
                array_push($children, ...($child->isElement('figure') ? [$this->panel($child)] : $this->block($child)));
            }
        } else {
            $children = $this->flow($nodes, $node);
        }
        $captionPart = $caption === null ? [] : ['caption' => $this->caption($caption)];
        if ($group) {
            return FigureGroups::mark(['type' => 'figure_group', 'children' => $children] + $captionPart
                + Attrs::withoutClasses(Attrs::of($node, $this->context), ['carve-figure-group']), $node, $this->context);
        }
        $own = Attrs::withoutClasses(Attrs::of($node, $this->context), $drop);
        if ($caption !== null) {
            $children = $this->joinCaptionedAlt($children, $node);
        }
        $only = count($children) === 1 ? $children[0] : null;
        if ($only !== null && self::takesCaption($only, $caption !== null)) {
            $collapsed = $this->mergeFigureAttributes($node, array_merge($only, $captionPart), $own);

            return $collapsed['type'] === 'figure_group' ? FigureGroups::mark($collapsed, $node, $this->context) : $collapsed;
        }

        return FigureGroups::mark(['type' => 'figure_group', 'children' => $children] + $captionPart + $own, $node, $this->context);
    }

    /**
     * The image of a paragraph that only its wrapped alt text keeps from being a block image (C2-B-197).
     *
     * @param array<string, mixed> $block
     *
     * @return array<string, mixed>|null
     */
    private static function wrappedImage(array $block): ?array
    {
        $children = $block['type'] === 'paragraph' ? J::nodes($block) : [];
        $only = count($children) === 1 ? $children[0] : null;
        if ($only === null || $only['type'] !== 'image' || ($only['refForm'] ?? null) === 'shortcut') {
            return null;
        }

        return self::altWraps($only) ? $only : null;
    }

    /**
     * C2-M-043: only a block image takes a caption, so the alt text of a captioned image stands on one line.
     *
     * @param array<array<string, mixed>> $children
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     *
     * @return array<array<string, mixed>>
     */
    private function joinCaptionedAlt(array $children, HtmlNode $node): array
    {
        $image = count($children) === 1 ? self::wrappedImage($children[0]) : null;
        if ($image === null) {
            return $children;
        }
        $this->context->report($node, 'import-whitespace-normalized', 'Line break in the alt text of a captioned image read as a space');

        return [array_merge($children[0], ['role' => 'image', 'children' => [Whitespace::joinAltLines($image)]])];
    }

    /**
     * C2-M-043: figure attributes precede the captionable block's attributes; later scalar values win.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<string, mixed> $block
     * @param array<string, mixed> $figure
     *
     * @return array<string, mixed>
     */
    private function mergeFigureAttributes(HtmlNode $node, array $block, array $figure): array
    {
        if (Attrs::hasLanguage($figure) && Attrs::hasLanguage($block)) {
            $this->context->report($node, 'import-attribute-dropped', 'Figure lang replaced by the child');
            unset($figure['lang']);
            $figure = Attrs::withoutKeys($figure, ['lang']);
        }
        $outer = J::attrs($figure);
        $inner = J::attrs($block);
        $attrs = $outer;
        if (J::classes($inner) !== []) {
            $attrs['classes'] = array_merge(J::classes($outer), J::classes($inner));
        }
        if (isset($inner['id'])) {
            if (isset($outer['id'])) {
                $this->context->report($node, 'import-attribute-dropped', 'Figure id replaced by the child id');
            }
            $attrs['id'] = $inner['id'];
        }
        $pairs = J::pairs($outer);
        foreach (J::pairs($inner) as [$key, $value]) {
            $found = false;
            foreach ($pairs as $index => [$oldKey]) {
                if ($oldKey === $key) {
                    $pairs[$index][1] = $value;
                    $this->context->report($node, 'import-attribute-dropped', 'Figure attribute ' . $key . ' replaced by the child');
                    $found = true;

                    break;
                }
            }
            if (!$found) {
                $pairs[] = [$key, $value];
            }
        }
        if ($pairs !== []) {
            $attrs['keyValues'] = $pairs;
        }
        if ($attrs !== []) {
            $block['attrs'] = $attrs;
        }
        foreach (['lang', 'dir'] as $field) {
            if (isset($figure[$field]) && !isset($block[$field])) {
                $block[$field] = $figure[$field];
            } elseif (isset($figure[$field], $block[$field])) {
                $this->context->report($node, 'import-attribute-dropped', 'Figure ' . $field . ' replaced by the child');
            }
        }

        return $block;
    }

    /**
     * C2-M-043, C2-A-082: the blocks with a caption slot, which the figure's caption may fill; a figure group is one.
     *
     * @param array<string, mixed> $block
     * @param bool $captioned
     *
     * @return bool
     */
    private static function takesCaption(array $block, bool $captioned): bool
    {
        if (!$captioned && self::wrappedImage($block) !== null) {
            return true;
        }
        $slot = in_array($block['type'], ['code_block', 'block_quote', 'table', 'figure_group'], true)
            || ($block['type'] === 'paragraph' && isset($block['role']));

        return $slot && (!$captioned || !isset($block['caption']));
    }

    /**
     * @return array<string, mixed>
     */
    private function panel(HtmlNode $node): array
    {
        $inner = $node->elements();
        $panel = ($node->classes()[0] ?? null) === 'carve-figure-panel';
        if ($panel && count($inner) === 1 && $inner[0]->name === 'table' && count($node->attrs) === 1) {
            return $this->tables()->table($inner[0]);
        }

        return $this->figure($node, $panel ? ['carve-figure-panel'] : []);
    }

    /**
     * @return array<string, mixed>
     */
    public function caption(HtmlNode $node): array
    {
        $children = $this->blocks($node);
        foreach ($children as $child) {
            if ($child['type'] === 'paragraph' && !isset($child['caption']) && isset($child['role'])) {
                $this->context->captionRole = true;
            }
        }

        return ['type' => 'caption', 'children' => $children] + Attrs::of($node, $this->context);
    }

    /**
     * @return array<array<string, mixed>>
     */
    private function fallback(HtmlNode $node): array
    {
        if ($node->name === 'img') {
            $image = $this->inline->carriers->image($node);
            if (self::isBlockImage($image)) {
                return [['type' => 'paragraph', 'role' => 'image', 'children' => $image]];
            }

            $image = Whitespace::edges(Whitespace::breaks(Whitespace::coalesce($image), $node, $this->context), $node, $this->context);

            return $image === [] ? [] : [self::paragraph($image)];
        }
        $children = Whitespace::edges($this->inline->inline($node), $node, $this->context);

        return $children === [] ? [] : [self::paragraph($children)];
    }
}
