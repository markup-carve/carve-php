<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Import\Hub\DjotHtmlRenderer;
use MarkupCarve\Carve\Inline\Chars;
use SplObjectStorage;
use WeakMap;

/**
 * Inline content: the inline elements (C2-M-044 to C2-M-049), the elements without a counterpart read as spans
 * (C2-M-056) and raw content in a run (C2-M-065).
 *
 * @internal
 */
final class InlineReader
{
    /**
     * The elements whose inline content is the inline content of a block (C2-M-018).
     *
     * @var array<string, true>
     */
    private const EDGE = [
        'p' => true,
        'h1' => true,
        'h2' => true,
        'h3' => true,
        'h4' => true,
        'h5' => true,
        'h6' => true,
        'td' => true,
        'th' => true,
        'dt' => true,
        'caption' => true,
        'figcaption' => true,
    ];

    /**
     * @var array<string, string>
     */
    private const FORMATS = [
        'em' => 'emphasis',
        'i' => 'emphasis',
        'strong' => 'strong',
        'b' => 'strong',
        's' => 'strike',
        'strike' => 'strike',
        'del' => 'delete',
        'ins' => 'insert',
        'mark' => 'highlight',
        'u' => 'underline',
        'sub' => 'subscript',
        'sup' => 'superscript',
    ];

    /**
     * C2-M-069, C2-W-116: the inline nodes that need content.
     *
     * @var array<string, true>
     */
    private const NEEDS_CONTENT = [
        'emphasis' => true,
        'strong' => true,
        'strike' => true,
        'delete' => true,
        'insert' => true,
        'highlight' => true,
        'underline' => true,
        'subscript' => true,
        'superscript' => true,
        'span' => true,
    ];

    /**
     * C2-M-069, C2-W-116: the inline nodes whose value needs content.
     *
     * @var array<string, true>
     */
    private const VALUE_NEEDS_CONTENT = [
        'code' => true,
        'critic_comment' => true,
        'literal_inline' => true,
        'math' => true,
        'raw_inline' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const TABLE_PARTS = ['thead' => true, 'tbody' => true, 'tfoot' => true, 'tr' => true, 'td' => true, 'th' => true];

    /**
     * @var array<string>
     */
    private const TEX = ['application/x-tex', 'text/x-tex', 'LaTeX'];

    public readonly InlineCarriers $carriers;

    /**
     * During a probe of a ranged comment's range, the nodes already known to give nothing (C2-M-113).
     *
     * @var \SplObjectStorage<\MarkupCarve\Carve\Import\HtmlNode, true>|null
     */
    public ?SplObjectStorage $skip = null;

    /**
     * @var array<string, array<string, string>>
     */
    private array $texts = [];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, array<int, int>>
     */
    private WeakMap $siblingPositions;

    public function __construct(public readonly ImportContext $context)
    {
        $this->carriers = new InlineCarriers($this);
        $this->siblingPositions = new WeakMap();
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<\MarkupCarve\Carve\Import\HtmlNode>|null $nodes
     *
     * @return array<array<string, mixed>>
     */
    public function children(HtmlNode $node, ?array $nodes = null): array
    {
        $sources = $nodes ?? $node->children;
        $dropped = [];
        $out = $this->separated($sources, $dropped);
        $split = $this->context->splitLines;
        $out = Whitespace::breaks(Whitespace::coalesce($out), $node, $this->context, $sources, $dropped, keepSources: $split);
        if ($split) {
            $out = Whitespace::onlyBreakSources($out);
        }

        return isset(self::EDGE[$node->name]) && !$node->foreign ? Whitespace::edges($out, $node, $this->context) : $out;
    }

    /**
     * C2-M-014: the inline content of `$nodes`, where a space keeps a block element apart from the content beside it.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param array<true> $dropped Set to the positions that give no content.
     *
     * @return array<array<string, mixed>>
     */
    private function separated(array $nodes, array &$dropped): array
    {
        $out = [];
        $boundary = false;
        foreach ($nodes as $i => $child) {
            $part = $this->inline($child);
            $block = $child->isElement() && self::separates($child);
            $boundary = $boundary || $block;
            if ($part === []) {
                $dropped[$i] = true;

                continue;
            }
            if ($boundary && $out !== [] && !self::isSpacing($out[count($out) - 1], true) && !self::isSpacing($part[0], false)) {
                $out[] = ['type' => 'text', 'value' => ' '];
            }
            array_push($out, ...$part);
            $boundary = $block;
        }

        return $out;
    }

    /**
     * Whether an element starts and ends lines of its own; a dropped element such as `<meta>` shows nothing.
     */
    private static function separates(HtmlNode $node): bool
    {
        return isset(self::TABLE_PARTS[$node->name]) || (Elements::isBlock($node) && Elements::treatment($node) !== 'drop');
    }

    /**
     * Whether `$item` starts or ends with whitespace or a break, its own or that of the content at its edge.
     *
     * @param array<string, mixed> $item
     * @param bool $end
     */
    private static function isSpacing(array $item, bool $end): bool
    {
        while (isset($item['children']) && $item['type'] !== 'inline_footnote' && $item['type'] !== 'citation_group') {
            // Read in place: J::nodes() would copy the whole list at every edge.
            $children = $item['children'];
            $edge = is_array($children) ? $children[$end ? count($children) - 1 : 0] ?? null : null;
            if (!is_array($edge)) {
                return false;
            }
            /** @var array<string, mixed> $item */
            $item = $edge;
        }
        if ($item['type'] !== 'text') {
            return $item['type'] === 'soft_break' || $item['type'] === 'hard_break';
        }
        $value = J::str($item, 'value');
        $byte = $value === '' ? 0 : ord($value[$end ? -1 : 0]);
        if ($byte < 0x80) {
            return $byte === 0x20 || ($byte >= 0x09 && $byte <= 0x0D);
        }
        $char = $end ? mb_substr($value, -1, 1, 'UTF-8') : mb_substr($value, 0, 1, 'UTF-8');

        return preg_match('/^[' . DjotHtmlRenderer::JS_SPACE . ']$/Du', $char) === 1;
    }

    /**
     * @return array<array<string, mixed>>
     */
    public function inline(HtmlNode $node): array
    {
        if ($this->skip !== null && isset($this->skip[$node])) {
            return [];
        }
        if ($node->isText()) {
            if (strlen($node->name) <= 32 && strpbrk($node->name, "\r\n\0") === false) {
                // One shared array per short text, as HtmlImporter::shareTexts() leaves the tree (carve-php#5722).
                return $node->name === '' ? [] : [$this->texts[$node->name] ??= ['type' => 'text', 'value' => $node->name]];
            }

            return Whitespace::soft($node->name, $this->context->splitLines ? $node : null);
        }
        if ($node->isComment()) {
            return $this->raw($node);
        }
        if ($node->isElement()) {
            return $this->element($node);
        }
        $this->context->report($node, 'import-element-dropped', 'Doctype dropped');

        return [];
    }

    /**
     * C2-M-065, C2-M-066: a comment or raw element in inline content.
     *
     * @return array<array<string, mixed>>
     */
    public function raw(HtmlNode $node): array
    {
        if (!Elements::keepsRaw($node, $this->context)) {
            return [];
        }

        return [['type' => 'raw_inline', 'format' => 'html', 'value' => Elements::outer($node)]];
    }

    /**
     * @return array<array<string, mixed>>
     */
    private function element(HtmlNode $node): array
    {
        $use = Snippets::inline($node, $this->context);
        if ($use !== null) {
            return $use;
        }
        $nodes = $this->elementInline($node);

        return $this->context->splitLines ? $this->splitAtBreaks($nodes, $node) : $nodes;
    }

    /**
     * The inline content of a stanza as its lines, each with the break that ends it (carve#7425).
     *
     * @param array<array<string, mixed>> $children
     *
     * @return non-empty-array<array{children: array<array<string, mixed>>, end: array<string, mixed>|null}>
     */
    public static function partsAtBreaks(array $children): array
    {
        $parts = [];
        $part = [];
        foreach ($children as $child) {
            if ($child['type'] === 'soft_break' || $child['type'] === 'hard_break') {
                $parts[] = ['children' => $part, 'end' => $child];
                $part = [];
            } else {
                $part[] = $child;
            }
        }
        $parts[] = ['children' => $part, 'end' => null];

        return $parts;
    }

    /**
     * carve#7425, C2-H-186: an inline element around a line end of a stanza is one copy per line with the breaks
     * between them. A copy that holds nothing is not written; when none holds anything, C2-M-069 reads the empty element.
     *
     * @param array<array<string, mixed>> $nodes
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     *
     * @return array<array<string, mixed>>
     */
    private function splitAtBreaks(array $nodes, HtmlNode $node): array
    {
        $out = [];
        foreach ($nodes as $item) {
            // A note has lines of its own.
            $parts = isset($item['children']) && $item['type'] !== 'inline_footnote' ? self::partsAtBreaks(J::nodes($item)) : [];
            if (count($parts) < 2) {
                $out[] = $item;
            } else {
                array_push($out, ...$this->lineCopies($item, $parts, $node));
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<array{children: array<array<string, mixed>>, end: array<string, mixed>|null}> $parts
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     *
     * @return array<array<string, mixed>>
     */
    private function lineCopies(array $item, array $parts, HtmlNode $node): array
    {
        $out = [];
        $cost = null;
        foreach ($parts as ['children' => $children, 'end' => $end]) {
            if ($children !== []) {
                $first = $cost === null;
                $cost ??= CopyBudget::cost($item);
                if ($first || $this->context->copyBudget->draw($cost, $node, $this->context)) {
                    $out[] = $this->lineCopy($item, $children, $first);
                } else {
                    array_push($out, ...$children);
                }
            }
            if ($end !== null) {
                $out[] = $end;
            }
        }

        return $cost !== null ? $out : [...$this->nonEmpty([['children' => []] + $item], $node), ...$out];
    }

    /**
     * The copy of `$item` on one line; an id stays on the first one (C2-M-072).
     *
     * @param array<string, mixed> $item
     * @param array<array<string, mixed>> $children
     * @param bool $first
     *
     * @return array<string, mixed>
     */
    private function lineCopy(array $item, array $children, bool $first): array
    {
        $item['children'] = $children;
        if ($first) {
            return $item;
        }
        $attrs = J::attrs($item);
        unset($attrs['id'], $item['attrs']);
        if ($attrs !== []) {
            $item['attrs'] = $attrs;
        }
        $form = $item['_referenceFormCarrier'] ?? null;
        if (is_int($form)) {
            // Each copy is read back on its own.
            $item['_referenceFormCarrier'] = count($this->context->referenceForms);
            $this->context->referenceForms[] = $this->context->referenceForms[$form];
        }

        return $item;
    }

    /**
     * @return array<array<string, mixed>>
     */
    private function elementInline(HtmlNode $node): array
    {
        $own = $this->carriers->read($node);
        if ($own !== null) {
            return $this->nonEmpty($own, $node, true);
        }
        $kept = $this->treated($node) ?? $this->leaf($node);
        if ($kept !== null) {
            return $this->nonEmpty($kept, $node, true);
        }
        $children = $this->children($node);
        $type = self::FORMATS[$node->name] ?? null;
        if ($type !== null) {
            $mapped = Attrs::of($node, $this->context);
            if ($type === 'insert' || $type === 'delete') {
                $mapped = Attrs::renamedKeys($mapped, ['data-author' => 'author']);
            }

            return $this->nonEmpty([['type' => $type, 'children' => $children] + $mapped], $node);
        }

        return match ($node->name) {
            'a' => $this->nonEmpty($this->carriers->links->link($node, $children), $node),
            'abbr' => $this->abbreviation($node, $children),
            'time', 'kbd' => [$this->semanticSpan($node, $children)],
            default => $this->nonEmpty([['type' => 'span', 'children' => $children] + Attrs::of($node, $this->context)], $node),
        };
    }

    /**
     * C2-M-056, C2-M-058, C2-M-014: the treatment of an element in inline content, before its row reads it.
     *
     * @return array<array<string, mixed>>|null
     */
    private function treated(HtmlNode $node): ?array
    {
        $kind = Elements::treatment($node);
        if ($kind === 'drop') {
            Elements::drop($node, $this->context);

            return [];
        }
        // C2-M-066: an `<input>` that is no task box, which its item reads, is raw.
        if ($kind === 'raw' || $node->name === 'input') {
            return $this->raw($node);
        }
        if ($kind === 'unwrap' || Elements::isOrphan($node)) {
            if ($node->name !== 'html' && $node->name !== 'body') {
                $this->context->report($node, 'import-element-mapped', 'HTML ' . $node->name . ' unwrapped');
            }

            return $this->children($node);
        }
        if ($kind === 'map' && !Elements::isBlock($node)) {
            return null;
        }
        $this->context->report($node, 'import-element-mapped', 'HTML ' . $node->name . ' read as a span');

        return $this->nonEmpty([['type' => 'span', 'children' => $this->children($node)] + Attrs::of($node, $this->context)], $node);
    }

    /**
     * The elements whose children are not read as inline content (C2-M-045 to C2-M-049).
     *
     * @return array<array<string, mixed>>|null
     */
    private function leaf(HtmlNode $node): ?array
    {
        return match ($node->name) {
            'br' => [Breaks::of($node, $this->context)],
            'img' => $this->carriers->links->image($node),
            'math' => $this->math($node),
            'ruby' => $this->ruby($node),
            'code' => [['type' => 'code', 'value' => Elements::codeValue($node, $this->context)] + Attrs::of($node, $this->context)],
            default => null,
        };
    }

    /**
     * C2-M-069: an inline node that needs content and has none is dropped. An attributed span and a link with a
     * destination have empty source spellings, so neither needs content.
     * With `$valuesOnly`, only the value inlines are checked.
     *
     * @param array<array<string, mixed>> $nodes
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param bool $valuesOnly
     *
     * @return array<array<string, mixed>>
     */
    public function nonEmpty(array $nodes, HtmlNode $node, bool $valuesOnly = false): array
    {
        $out = [];
        foreach ($nodes as $item) {
            $type = J::str($item, 'type');
            $empty = isset(self::VALUE_NEEDS_CONTENT[$type])
                ? ($item['value'] ?? null) === ''
                : !$valuesOnly && isset(self::NEEDS_CONTENT[$type]) && ($item['children'] ?? null) === [];
            if (!$empty) {
                $out[] = $item;

                continue;
            }
            $kept = isset($item['attrs']);
            if ($item['type'] === 'span' && ($kept || isset($item['lang']) || isset($item['dir']))) {
                $out[] = $item;

                continue;
            }
            if ($kept || (isset($item['lang']) && $item['lang'] !== '') || isset($item['dir'])) {
                $this->context->report($node, 'import-structure-repaired', 'Empty HTML ' . $node->name . ' with attributes dropped');
            }
        }

        return $out;
    }

    /**
     * C2-M-047: an abbreviation that a template defines, or a span with the key `abbr`.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<array<string, mixed>> $children
     *
     * @return array<array<string, mixed>>
     */
    private function abbreviation(HtmlNode $node, array $children): array
    {
        $expansion = $node->attr('title');
        $key = $node->plain();
        $definition = $this->context->abbreviations[$key] ?? null;
        if (
            $definition !== null && ($definition['expansion'] ?? null) === $expansion
            && $node->elements() === []
            && !$this->context->gfmAbbreviationWords
        ) {
            $abbreviation = ['type' => 'abbreviation', 'key' => $key, 'namespace' => 'abbr', 'expansion' => $expansion];

            return [$abbreviation + Attrs::of($node, $this->context, ['title'])];
        }
        if (
            $definition !== null && count($children) === 1 && ($children[0]['type'] ?? null) === 'text'
            && ($children[0]['value'] ?? null) === $key
            && (!$this->context->gfmAbbreviationWords || $this->abbreviationWord($node))
        ) {
            // The semantic span's Carve spelling resolves its text against the definition. Import that same child so
            // the source reads back without thousands of false text losses in a document with repeated abbr tags.
            $children = [
                [
                    'type' => 'abbreviation',
                    'key' => $key,
                    'namespace' => 'abbr',
                    'expansion' => $definition['expansion'],
                ],
            ];
        }

        return [$this->semanticSpan($node, $children)];
    }

    private function abbreviationWord(HtmlNode $node): bool
    {
        return !Chars::isWord($this->abbreviationNeighbor($node, true))
            && !Chars::isWord($this->abbreviationNeighbor($node, false));
    }

    private function abbreviationNeighbor(HtmlNode $node, bool $left): int
    {
        while ($node->parent !== null) {
            $parent = $node->parent;
            $index = $this->siblingIndex($node, $parent);
            if ($index === false) {
                return -1;
            }
            $step = $left ? -1 : 1;
            for ($i = $index + $step; isset($parent->children[$i]); $i += $step) {
                $sibling = $parent->children[$i];
                if ($sibling->kind === HtmlNode::COMMENT) {
                    continue;
                }
                $text = $sibling->plain();

                return $text === '' ? -1 : ($left ? Chars::before($text, strlen($text)) : Chars::at($text, 0));
            }
            if (Elements::isBlock($parent)) {
                return -1;
            }
            $node = $parent;
        }

        return -1;
    }

    private function siblingIndex(HtmlNode $node, HtmlNode $parent): int|false
    {
        if (!isset($this->siblingPositions[$parent])) {
            $positions = [];
            foreach ($parent->children as $i => $child) {
                if (!is_int($i)) {
                    continue;
                }
                $positions[spl_object_id($child)] = $i;
            }
            $this->siblingPositions[$parent] = $positions;
        }

        return $this->siblingPositions[$parent][spl_object_id($node)] ?? false;
    }

    /**
     * C2-M-047, C2-H-075: the span whose key names the element, with the value of the attribute it derives from.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<array<string, mixed>> $children
     *
     * @return array<string, mixed>
     */
    private function semanticSpan(HtmlNode $node, array $children): array
    {
        $target = ['abbr' => 'title', 'time' => 'datetime'][$node->name] ?? null;
        $value = $target === null ? '' : Attrs::oneLine($node, $target, $node->attr($target) ?? '', $this->context);
        $mapped = Attrs::of($node, $this->context, $target === null ? [] : [$target]);
        $attrs = J::attrs($mapped);
        // C2-M-047: an authored attribute named like the built key keeps its place in upper case.
        $pairs = array_map(
            static fn (array $pair): array => $pair[0] === $node->name ? [strtoupper($pair[0]), $pair[1]] : $pair,
            J::pairs($attrs),
        );
        $attrs['keyValues'] = array_merge([[$node->name, $value]], $pairs);
        $mapped['attrs'] = $attrs;

        return ['type' => 'span', 'children' => $children] + $mapped;
    }

    public static function texSource(HtmlNode $node): ?string
    {
        foreach ($node->elements() as $child) {
            foreach ($child->elements() as $grand) {
                if ($grand->name === 'annotation' && in_array($grand->attr('encoding'), self::TEX, true)) {
                    return $grand->plain();
                }
            }
        }

        return $node->attr('alttext');
    }

    /**
     * C2-M-049: MathML with a TeX source is math; without one it is its text.
     *
     * @return array<array<string, mixed>>
     */
    private function math(HtmlNode $node): array
    {
        $source = self::texSource($node);
        if ($source !== null) {
            $value = Whitespace::mathValue($source, $node, $this->context);

            return [['type' => 'math', 'display' => $node->attr('display') === 'block', 'value' => $value]];
        }
        $this->context->report($node, 'import-element-mapped', 'MathML without a TeX source read as its text');

        return Whitespace::soft($node->plain(), $node);
    }

    /**
     * C2-M-048: each `<rt>` closes a pair; `<rp>` is dropped without a report; a base with no `<rt>` is text.
     *
     * @return array<array<string, mixed>>
     */
    private function ruby(HtmlNode $node): array
    {
        $pairs = [];
        $base = [];
        foreach ($node->children as $child) {
            if ($child->isElement('rt')) {
                $pairs[] = [
                    'type' => 'ruby_pair',
                    'base' => Whitespace::withoutSources(Whitespace::coalesce($base)),
                    'annotation' => Whitespace::withoutSources($this->children($child)),
                ];
                $base = [];
            } elseif ($child->isElement('rb')) {
                array_push($base, ...$this->children($child));
            } elseif (!$child->isElement('rp')) {
                array_push($base, ...$this->inline($child));
            }
        }
        if ($base !== []) {
            $this->context->report($node, 'import-structure-repaired', 'Ruby base without annotation read as text');
        }

        $base = Whitespace::withoutSources($base);

        return $pairs === [] ? $base : array_merge([['type' => 'ruby', 'pairs' => $pairs] + Attrs::of($node, $this->context)], $base);
    }
}
