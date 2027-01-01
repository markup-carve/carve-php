<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Generated\Tables;
use WeakMap;

/**
 * Blocks: the flow of C2-M-011 to C2-M-013, the block elements (C2-M-023 to C2-M-030), the conventions of C2-M-035 on
 * blocks, and the elements without a counterpart read as divs (C2-M-056 to C2-M-060).
 *
 * @internal
 */
final class BlockReader
{
    use BlockReaderSections;
    use BlockReaderLines;
    use BlockReaderFigures;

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

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, array{int, int}> For a parent, an index of its children and
     *   that of the first block behind it.
     */
    private WeakMap $nextBlocks;

    public function __construct(InlineReader $inline)
    {
        $this->nextBlocks = new WeakMap();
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
            $template = $top && $node->name === 'template' && ($this->context->templates[$node] ?? []) !== [];
            if (!$template && self::isPhrasing($node)) {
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
            $blocks = $this->context->templates[$node];
            if ($blocks !== [] || !$node->has('data-carve-frontmatter')) {
                return $blocks;
            }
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
        if ($kind === 'raw') {
            $carrier = Templates::carrierOf($node);
            if ($carrier !== null && !$node->has('data-carve-frontmatter')) {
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
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => $this->withContent(
                $this->heading($node, (int)$node->name[1]),
                $node,
                $this->context->throughHub,
            ),
            'hr' => [['type' => 'thematic_break'] + Attrs::of($node, $this->context)],
            'blockquote' => [['type' => 'block_quote', 'children' => $this->blocks($node)] + Attrs::of($node, $this->context)],
            'section' => $this->section($node, false),
            'aside' => $this->admonition($node),
            default => null,
        };
    }

    /**
     * C2-M-069: a paragraph, heading or term with no content is dropped; a drop that loses an attribute is reported.
     * So is a heading of Djot, Markdown or GFM (carve#8879): its author wrote a heading, where empty HTML tags carry nothing.
     *
     * @param array<string, mixed> $block
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param bool $authoredHeading Whether the block is a heading of Djot, Markdown or GFM input.
     *
     * @return array<array<string, mixed>>
     */
    public function withContent(array $block, HtmlNode $node, bool $authoredHeading = false): array
    {
        if ($block['children'] !== []) {
            return [$block];
        }
        if (isset($block['attrs']) || isset($block['lang']) || isset($block['dir'])) {
            $this->context->report($node, 'import-structure-repaired', 'Empty HTML ' . $node->name . ' with attributes dropped');
        } elseif ($authoredHeading) {
            $this->context->report($node, 'import-structure-repaired', 'Empty heading dropped');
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
        // The renderer names an admonition by its title, so without a title the name is the author's.
        $omit = [
            ...(isset($parts['title']) ? ['aria-labelledby'] : []),
            ...($node->attr('aria-label') === $generated ? ['aria-label'] : []),
        ];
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
        $mapped = $this->withoutGeneratedName($node, Attrs::of($node, $this->context, [], true));
        $kind = J::classes(J::attrs($mapped))[0] ?? '';
        if (in_array($kind, $node->classes(), true) && (Tables::DIV_NAME_KINDS[$kind] ?? null) === 'directive') {
            return ['type' => 'directive', 'kind' => $kind] + $parts + ['children' => $this->flow($rest, $node)]
                + Attrs::withoutClasses($mapped, [$kind]);
        }

        return ['type' => 'div'] + $parts + ['children' => $this->flow($rest, $node)] + $mapped;
    }

    /**
     * C2-M-101: the `aria-label` of a tabs or code group that equals its `labels` string is the renderer's, not an
     * attribute (carve-js#5827).
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<string, mixed> $mapped
     *
     * @return array<string, mixed>
     */
    private function withoutGeneratedName(HtmlNode $node, array $mapped): array
    {
        $attrs = J::attrs($mapped);
        $first = J::classes($attrs)[0] ?? '';
        $key = in_array($first, $node->classes(), true) ? (self::GROUP_LABEL_KEYS[$first] ?? null) : null;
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
}
