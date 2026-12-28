<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlNode;
use MarkupCarve\Carve\Import\HtmlParser;
use MarkupCarve\Carve\Import\Notes;
use MarkupCarve\Carve\Options;
use Throwable;

/**
 * Resolves the opt-in Markdown spellings through the Carve renderer and the HTML hub. One instance serves one import,
 * so its memos of rendered payloads and fence lines end with it.
 *
 * @phpstan-type FenceEntry array{line: string, size: int, children: list<\MarkupCarve\Carve\Import\HtmlNode>}
 *
 * @internal
 */
final class MarkdownDialect
{
    /**
     * @var string
     */
    private const FENCE = 'data-carve-import-fence';

    /**
     * @var string
     */
    private const ATTRS = 'data-carve-import-attrs';

    /**
     * @var string
     */
    private const NOTE = 'data-carve-import-note';

    /**
     * @var string
     */
    private const ID = 'data-carve-import-id';

    /**
     * @var string
     */
    private const BODY = 'carveimportbodymark7193';

    /**
     * @var array<string, array<string, string>|null>
     */
    private array $attributeCache = [];

    /**
     * @var array<string, string>
     */
    private array $divCache = [];

    /**
     * @var array<string, bool>
     */
    private array $opensCache = [];

    /**
     * @return array<string, string>|null
     */
    public function attributes(string $payload): ?array
    {
        if (array_key_exists($payload, $this->attributeCache)) {
            return $this->attributeCache[$payload];
        }
        if (count($this->attributeCache) >= 1024) {
            $this->attributeCache = [];
        }
        try {
            $root = HtmlParser::parse(Carve::render('[x]' . $payload));
        } catch (Throwable) {
            return $this->attributeCache[$payload] = null;
        }
        $paragraph = $root->children[0] ?? null;
        $span = $paragraph?->children[0] ?? null;
        $text = $span?->children[0] ?? null;
        if (
            !$paragraph?->isElement('p') || count($paragraph->children) !== 1
            || !$span?->isElement('span') || count($span->children) !== 1
            || !$text?->isText() || $text->name !== 'x'
        ) {
            return $this->attributeCache[$payload] = null;
        }

        return $this->attributeCache[$payload] = $span->attrs;
    }

    /**
     * @param array<mixed> $children
     *
     * @return array<mixed>
     */
    public static function restoreNotes(array $children): array
    {
        foreach ($children as &$node) {
            if (!is_array($node)) {
                continue;
            }
            if (isset($node['children']) && is_array($node['children'])) {
                $node['children'] = self::restoreNotes($node['children']);
            }
            self::restoreCarrier($node);
        }
        unset($node);

        return $children;
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function restoreCarrier(array &$node): void
    {
            $attrs = $node['attrs'] ?? null;
        if (!is_array($attrs)) {
            return;
        }
        $pairs = $attrs['keyValues'] ?? [];
        if (!is_array($pairs)) {
            return;
        }
        foreach ($pairs as $index => $pair) {
            if (!is_array($pair) || !is_string($pair[0] ?? null) || !is_string($pair[1] ?? null)) {
                continue;
            }
            if ($pair[0] === self::ID) {
                $attrs['id'] = $pair[1];
                unset($pairs[$index]);
            }
            if ($pair[0] === self::NOTE && ($node['type'] ?? null) === 'span') {
                $node['type'] = 'inline_footnote';
                unset($pairs[$index]);
            }
        }
        $pairs = array_values($pairs);
        if ($pairs === []) {
            unset($attrs['keyValues']);
        } else {
            $attrs['keyValues'] = $pairs;
        }
        if ($attrs === []) {
            unset($node['attrs']);
        } else {
            $node['attrs'] = $attrs;
        }
    }

    public function prepare(HtmlNode $root, string $input, bool $fencedDivs, bool $attributes): void
    {
        $lines = preg_split('/\r\n|\r|\n/', $input) ?: [];
        $listed = [];
        if ($fencedDivs) {
            $this->walk($root, $lines, $listed, true);
        }
        if ($attributes) {
            $this->walk($root, $lines, $listed, false);
        }
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $parent
     * @param array<string> $lines
     * @param array<int, array<string, true>> $listed
     * @param bool $fences
     */
    private function walk(HtmlNode $parent, array $lines, array &$listed, bool $fences): void
    {
        foreach ($parent->children as $child) {
            if ($child->isElement()) {
                $this->walk($child, $lines, $listed, $fences);
            }
        }
        $parent->children = $fences
            ? $this->groupFences($parent->children, $parent)
            : $this->attachAttributes($parent->children, $parent, $lines, $listed);
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\HtmlNode $parent
     *
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private function groupFences(array $nodes, HtmlNode $parent): array
    {
        $root = [];
        $stack = [];
        foreach ($nodes as $node) {
            $line = $node->attr(self::FENCE);
            if ($line === null) {
                self::pushFenceChild($stack, $root, $node);

                continue;
            }
            $close = self::closingFence($stack, $line);
            if ($close >= 0) {
                while (isset($stack[$close])) {
                    $this->closeFence($stack, $root, $parent);
                }
            } elseif ($this->opens($line)) {
                $stack[] = ['line' => $line, 'size' => strspn($line, ':'), 'children' => []];
            } else {
                self::pushFenceChild($stack, $root, self::textParagraph($line, $parent));
            }
        }
        while ($stack !== []) {
            $this->closeFence($stack, $root, $parent);
        }

        return $root;
    }

    /**
     * @param list<FenceEntry> $stack
     * @param list<\MarkupCarve\Carve\Import\HtmlNode> $root
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     */
    private static function pushFenceChild(array &$stack, array &$root, HtmlNode $node): void
    {
        if ($stack === []) {
            $root[] = $node;
        } else {
            $top = array_pop($stack);
            $top['children'][] = $node;
            $stack[] = $top;
        }
    }

    /**
     * @param list<FenceEntry> $stack
     * @param list<\MarkupCarve\Carve\Import\HtmlNode> $root
     * @param \MarkupCarve\Carve\Import\HtmlNode $parent
     */
    private function closeFence(array &$stack, array &$root, HtmlNode $parent): void
    {
        $fence = array_pop($stack);
        if ($fence === null) {
            return;
        }
        $element = $this->renderedDiv($fence['line'], $fence['size'], $fence['children'], $parent);
        if ($element === null) {
            self::pushFenceChild($stack, $root, self::textParagraph($fence['line'], $parent));
            foreach ($fence['children'] as $child) {
                self::pushFenceChild($stack, $root, $child);
            }
        } else {
            self::pushFenceChild($stack, $root, $element);
        }
    }

    /**
     * @param list<FenceEntry> $stack
     * @param string $line
     */
    private static function closingFence(array $stack, string $line): int
    {
        $size = strspn($line, ':');
        if (trim(substr($line, $size)) !== '') {
            return -1;
        }
        for ($at = count($stack) - 1; $at >= 0; $at--) {
            if ($stack[$at]['size'] <= $size) {
                return $at;
            }
        }

        return -1;
    }

    private function opens(string $line): bool
    {
        if (array_key_exists($line, $this->opensCache)) {
            return $this->opensCache[$line];
        }
        if (count($this->opensCache) >= 1024) {
            $this->opensCache = [];
        }
        try {
            return $this->opensCache[$line] = self::findBody(
                HtmlParser::parse($this->divHtml($line, strspn($line, ':'))),
            ) !== null;
        } catch (Throwable) {
            return $this->opensCache[$line] = false;
        }
    }

    private function divHtml(string $line, int $size): string
    {
        if (isset($this->divCache[$line])) {
            return $this->divCache[$line];
        }
        if (count($this->divCache) >= 1024) {
            $this->divCache = [];
        }

        return $this->divCache[$line] = Carve::render(
            $line . "\n" . self::BODY . "\n" . str_repeat(':', $size) . "\n",
            new Options(roundtrip: true),
        );
    }

    /**
     * @param string $line
     * @param int $size
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $children
     * @param \MarkupCarve\Carve\Import\HtmlNode $parent
     */
    private function renderedDiv(string $line, int $size, array $children, HtmlNode $parent): ?HtmlNode
    {
        try {
            $root = HtmlParser::parse($this->divHtml($line, $size));
        } catch (Throwable) {
            return null;
        }
        $elements = $root->elements();
        if (count($elements) !== 1) {
            return null;
        }
        $element = $elements[0];
        $mark = self::findBody($element);
        if ($mark === null || $mark->parent === null) {
            return null;
        }
        $holder = $mark->parent;
        $at = array_search($mark, array_values($holder->children), true);
        if ($at === false) {
            return null;
        }
        foreach ($children as $child) {
            $child->parent = $holder;
        }
        array_splice($holder->children, $at, 1, $children);
        $element->parent = $parent;

        return $element;
    }

    private static function findBody(HtmlNode $parent): ?HtmlNode
    {
        foreach ($parent->children as $child) {
            if (!$child->isElement()) {
                continue;
            }
            if (
                $child->isElement('p') && count($child->children) === 1
                && $child->children[0]->isText() && $child->children[0]->name === self::BODY
            ) {
                return $child;
            }
            $found = self::findBody($child);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private static function textParagraph(string $value, HtmlNode $parent): HtmlNode
    {
        $paragraph = new HtmlNode(HtmlNode::ELEMENT, 'p');
        $paragraph->parent = $parent;
        $paragraph->append(new HtmlNode(HtmlNode::TEXT, $value));

        return $paragraph;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\HtmlNode $parent
     * @param array<string> $lines
     * @param array<int, array<string, true>> $listed
     *
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private function attachAttributes(array $nodes, HtmlNode $parent, array $lines, array &$listed): array
    {
        $out = [];
        for ($at = 0; isset($nodes[$at]); $at++) {
            $node = $nodes[$at];
            $payload = $node->attr(self::ATTRS);
            if ($payload === null) {
                $out[] = $node;

                continue;
            }
            $block = $node->isElement('div');
            $line = (int)($node->attr('data-carve-import-line') ?? 0);
            $adjacent = !$block || ($line > 0 && isset($lines[$line]) && self::hasAdjacentContent($lines, $line));
            $target = $adjacent
                ? ($block ? $this->blockTarget($nodes, $at, $parent, $lines, $listed) : self::inlineTarget($out))
                : null;
            $attrs = $this->attributes($payload);
            if ($target !== null && $attrs !== null) {
                $this->mergeAttributes($target, $attrs, $listed);

                continue;
            }
            $out[] = $block ? self::textParagraph($payload, $parent) : new HtmlNode(HtmlNode::TEXT, $payload);
            $out[array_key_last($out)]->parent = $parent;
        }

        return $out;
    }

    /**
     * A quote marker alone leaves the next content line blank, even though its source line is not empty. A list that ends
     * the input stands above what the rendering puts there: the section of the notes.
     *
     * @param array<string> $lines
     * @param int $line
     */
    private static function hasAdjacentContent(array $lines, int $line): bool
    {
        return ($lines[$line] === '' && !isset($lines[$line + 1])) || preg_match('/\A[ \t]*(?:>[ \t]*)*\z/', $lines[$line]) !== 1;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\HtmlNode $parent
     * @param int $at
     * @param array<string> $lines
     * @param array<int, array<string, true>> $listed
     */
    private function blockTarget(array &$nodes, int $at, HtmlNode $parent, array $lines, array &$listed): ?HtmlNode
    {
        for ($i = $at + 1; isset($nodes[$i]); $i++) {
            $node = $nodes[$i];
            if ($node->attr(self::ATTRS) !== null || $node->isBlank()) {
                continue;
            }
            if ($node->isElement()) {
                return $node;
            }
            $paragraph = self::textParagraph('', $parent);
            $end = $i;
            while (isset($nodes[$end]) && !self::isBlock($nodes[$end])) {
                $end++;
            }
            $paragraph->children = array_slice($nodes, $i, $end - $i);
            foreach ($paragraph->children as $child) {
                $child->parent = $paragraph;
            }
            $paragraph->children = $this->attachAttributes($paragraph->children, $paragraph, $lines, $listed);
            array_splice($nodes, $i, $end - $i, [$paragraph]);

            return $paragraph;
        }

        return null;
    }

    private static function isBlock(HtmlNode $node): bool
    {
        return $node->isElement() && in_array($node->name, [
            'address', 'aside', 'blockquote', 'details', 'div', 'dl', 'figure', 'h1', 'h2', 'h3',
            'h4', 'h5', 'h6', 'hr', 'li', 'ol', 'p', 'pre', 'section', 'table',
            'template', 'ul',
        ], true);
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $out
     */
    private static function inlineTarget(array $out): ?HtmlNode
    {
        for ($i = count($out) - 1; $i >= 0; $i--) {
            $node = $out[$i];
            if ($node->isBlank()) {
                continue;
            }
            if (
                $node->isElement('sup') && count($node->children) === 1
                && $node->children[0]->isElement('a') && $node->children[0]->has('data-footnote-ref')
            ) {
                return $node->children[0];
            }

            return $node->isElement() ? $node : null;
        }

        return null;
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<string, string> $attrs
     * @param array<int, array<string, true>> $listed
     */
    private function mergeAttributes(HtmlNode $node, array $attrs, array &$listed): void
    {
        $id = spl_object_id($node);
        $names = $listed[$id] ?? [];
        $call = $node->isElement('a') && $node->has('data-footnote-ref');
        // carve#7561: the attributes of a list never make an element note markup. The only section is that of the notes.
        if ($names === []) {
            Notes::settle($node, $call || $node->isElement('section'));
        }
        foreach ($attrs as $name => $value) {
            $key = $call && $name === 'id' ? self::ID : $name;
            if (!array_key_exists($key, $node->attrs)) {
                $node->attrs[$key] = $value;
            } elseif ($key === 'class') {
                $node->attrs[$key] = trim($node->attrs[$key] . ' ' . $value);
            } elseif (isset($names[$key])) {
                $node->attrs[$key] = $value;
            }
            $names[$key] = true;
        }
        $listed[$id] = $names;
    }
}
