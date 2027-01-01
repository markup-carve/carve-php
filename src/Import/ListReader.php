<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Generated\Tables;

/**
 * Lists and description lists (C2-M-031 to C2-M-036).
 *
 * @internal
 */
final class ListReader
{
    /**
     * C2-B-219: the bounds of an ordered start.
     *
     * @var int
     */
    private const START_MAX = 999999999;

    /**
     * @var array<string>
     */
    private const BOX_FIELDS = ['type', 'checked', 'disabled', 'aria-label'];

    /**
     * @var array<string, string>
     */
    private const EMPTY_COMMENT = ['type' => 'comment', 'form' => 'line', 'value' => ''];

    private ImportContext $context;

    public function __construct(private BlockReader $blocks)
    {
        $this->context = $blocks->inline->context;
    }

    /**
     * C2-M-031, C2-M-034, C2-M-070.
     *
     * @return array<array<string, mixed>>
     */
    public function list(HtmlNode $node): array
    {
        foreach ($node->children as $child) {
            if (!$child->isBlank() && !$child->isComment() && !$child->isElement('li')) {
                $this->context->report($child, 'import-structure-repaired', 'Non-item child of an HTML list dropped');
            }
        }
        $items = [];
        $bare = false;
        foreach ($node->elements() as $child) {
            if ($child->name === 'li') {
                $items[] = $this->item($child, $bare);
            }
        }
        if ($items === []) {
            $this->context->report($node, 'import-structure-repaired', 'HTML list with no item dropped');

            return [];
        }
        $tasks = array_filter($items, static fn (array $item): bool => isset($item['task'])) !== [];
        $editor = $tasks && $node->attr('data-type') === 'taskList' ? ['data-type'] : [];
        $mapped = Attrs::of($node, $this->context, ['start', 'type', 'data-delim', ...$editor]);
        $out = [
            'type' => 'list',
            'children' => $items,
            'marker' => $this->marker($node),
            'spacing' => $this->spacing($node, $items, $bare),
        ];

        return [$out + ($tasks ? Attrs::withoutClasses($mapped, ['task-list']) : $mapped)];
    }

    /**
     * C2-M-031, C2-H-186 `data-marker`.
     *
     * @return array<string, mixed>
     */
    private function marker(HtmlNode $node): array
    {
        $carried = $node->attr('data-marker');
        if ($node->name !== 'ol') {
            if ($carried === null || $carried === '-' || $carried === '*') {
                return ['kind' => 'bullet', 'char' => $carried ?? '-'];
            }
            $this->context->ignoredCarrier($node, 'data-marker', 'the bullet is not a list marker');

            return ['kind' => 'bullet', 'char' => '-'];
        }
        if ($carried !== null) {
            $this->context->ignoredCarrier($node, 'data-marker', 'an ordered list has no bullet');
        }
        $type = $node->attr('type');
        $marker = [
            'kind' => 'ordered',
            'style' => in_array($type, ['a', 'A', 'i', 'I'], true) ? $type : '1',
            'delimiter' => $node->attr('data-delim') === ')' ? ')' : '.',
        ];
        $start = $this->start($node, $marker['style'] === '1' ? 0 : 1);

        return $start === null || $start === 1 ? $marker : $marker + ['start' => $start];
    }

    /**
     * C2-M-031, C2-B-045: the `start` of `<ol>`; one below `least`, which is 1 on a list of letters or roman numerals, or
     * above the bound is dropped and reported. HTML ignores a value that is no integer.
     */
    private function start(HtmlNode $node, int $least): ?int
    {
        $raw = $node->attr('start');
        if ($raw === null || preg_match('/\A[ \t\n\f\r]*[+-]?[0-9]/', $raw) !== 1) {
            return null;
        }
        $start = TableReader::htmlInteger($raw);
        if ($start !== null && $start >= $least && $start <= self::START_MAX) {
            return $start;
        }
        $message = 'Ordered start ' . $raw . ' dropped: it lies outside ' . $least . ' to ' . self::START_MAX;
        $this->context->report($node, 'import-attribute-dropped', $message);

        return null;
    }

    /**
     * C2-M-033, C2-H-185, C2-H-186: `data-carve-tight` and `data-carve-loose`.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<array<string, mixed>> $items
     * @param bool $bare An item holds a run that C2-M-012 reads as a paragraph.
     *
     * @return string
     */
    private function spacing(HtmlNode $node, array $items, bool $bare): string
    {
        if ($node->has('data-carve-tight') && $node->has('data-carve-loose')) {
            $this->context->ignoredCarrier($node, 'data-carve-tight and data-carve-loose', 'they contradict each other');

            return $this->measuredSpacing($node, $items);
        }
        if ($node->has('data-carve-loose')) {
            if (count($items) <= 1) {
                $this->context->ignoredCarrier($node, 'data-carve-loose', 'a list with one item is tight');

                return 'tight';
            }
            if ($bare) {
                $this->context->ignoredCarrier($node, 'data-carve-loose', 'an item writes a paragraph bare');

                return $this->measuredSpacing($node, $items);
            }

            return 'loose';
        }
        if ($node->has('data-carve-tight')) {
            $loose = self::hasLooseItem($node, true);
            if (!$loose) {
                return 'tight';
            }
            $this->context->ignoredCarrier($node, 'data-carve-tight', 'an item writes its first paragraph as an element');

            return count($items) > 1 ? 'loose' : 'tight';
        }

        return $this->measuredSpacing($node, $items);
    }

    /**
     * C2-M-033: the spacing of a list on which no spacing carrier was accepted.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<array<string, mixed>> $items
     *
     * @return string
     */
    private function measuredSpacing(HtmlNode $node, array $items): string
    {
        if (count($items) <= 1) {
            return 'tight';
        }
        if (self::hasLooseItem($node, false)) {
            return 'loose';
        }
        foreach ($items as $item) {
            if (count(array_filter(J::nodes($item), static fn (array $c): bool => $c['type'] !== 'list')) > 1) {
                return 'loose';
            }
        }

        return 'tight';
    }

    /**
     * C2-H-034: a loose list writes the first paragraph of an item as `<p>`, which a tight list leaves bare.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param bool $carrier Under `data-carve-tight`, a `<p>` that C2-H-018 keeps for its run is no loose sign (C2-H-186).
     *
     * @return bool
     */
    private static function hasLooseItem(HtmlNode $node, bool $carrier): bool
    {
        foreach ($node->elements() as $item) {
            if ($item->name !== 'li') {
                continue;
            }
            foreach ($item->children as $at => $child) {
                if ($child->isElement('p')) {
                    if ($child->attrs === [] && !($carrier && self::keptForRun($child, array_slice($item->children, $at + 1)))) {
                        return true;
                    }

                    break;
                }
                if (!$child->isBlank() && !$child->isElement('input')) {
                    break;
                }
            }
        }

        return false;
    }

    /**
     * C2-H-018: a tight item keeps its first `<p>` when the bare run would not read back as that paragraph: the
     * content is only `<img>` elements, whitespace and comments (C2-M-013), only raw spans (C2-M-065), or a bare `<img>`
     * follows (C2-M-012).
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $p
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $after The later children of the item.
     *
     * @return bool
     */
    private static function keptForRun(HtmlNode $p, array $after): bool
    {
        foreach ($after as $next) {
            if ($next->isBlank() || $next->isComment()) {
                continue;
            }
            if ($next->isElement('img')) {
                return true;
            }

            break;
        }

        $solid = array_filter($p->children, static fn (HtmlNode $node): bool => !$node->isBlank());

        $isRaw = static fn (HtmlNode $node): bool => Elements::isRaw($node) || Elements::isRawSpan($node);

        return Elements::isImageRun($p->children) || ($solid !== [] && array_filter($solid, $isRaw) === $solid);
    }

    /**
     * C2-M-032: the task box of an item, its state, and the class and style every render gives the item.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param bool $bare Set when the item holds a run that reads as a paragraph.
     *
     * @return array<string, mixed>
     */
    private function item(HtmlNode $node, bool &$bare): array
    {
        $labeled = self::labeledBox($node);
        $boxes = array_values(array_filter($node->elements(), static fn (HtmlNode $c): bool => $c->isCheckbox()));
        if ($labeled !== null) {
            array_unshift($boxes, $labeled[1]);
        }
        $box = $boxes[0] ?? null;
        foreach (array_slice($boxes, 1) as $further) {
            $this->context->report($further, 'import-element-dropped', 'A further checkbox of a task item dropped');
        }
        if ($box !== null && array_diff(array_keys($box->attrs), self::BOX_FIELDS) !== []) {
            $this->context->report($box, 'import-attribute-dropped', 'Checkbox attributes outside task state dropped');
        }
        $label = $labeled[0] ?? null;
        $nodes = $this->besideBoxes($node, $boxes, $label);
        $body = $labeled === null ? null : self::bodyDiv($nodes);
        if ($body !== null) {
            $nodes = self::withoutBodyDiv($nodes, $body);
        }
        if ($box !== null) {
            self::trimAfterBox($labeled === null ? self::nextTo($box, $node) : $nodes[0] ?? null);
        }
        // C2-M-032, C2-M-053: only a task item reads `data-task-state` into its mark; any other item keeps it as a key.
        $mapped = Attrs::of($node, $this->context, $box === null ? [] : ['data-task-state', ...self::taskMarkers($node)]);
        $run = false;
        $out = ['type' => 'list_item', 'children' => self::body($this->blocks->flow($nodes, $node, false, $run))];
        // The text of an editor's body `<div>` stands in an element, so only a run beside it is bare.
        $beside = $body === null ? [] : array_filter($node->children, static fn (HtmlNode $c): bool => $c !== $label);
        $bare = $bare || ($body === null ? $run : $this->hasBareRun($beside));
        if ($box === null) {
            return $out + $mapped;
        }
        $out['task'] = ['mark' => $this->taskMark($node, $box)];

        return $out + self::withoutStyle(Attrs::withoutClasses($mapped, ['task']));
    }

    /**
     * The children of the item without its boxes and their label.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $item
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $boxes
     * @param \MarkupCarve\Carve\Import\HtmlNode|null $label Null where there are no boxes.
     *
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private function besideBoxes(HtmlNode $item, array $boxes, ?HtmlNode $label): array
    {
        if ($boxes === []) {
            return array_values($item->children);
        }

        $ids = array_flip(array_map(spl_object_id(...), $boxes));

        return array_values(array_filter(
            $item->children,
            static fn (HtmlNode $child): bool => !isset($ids[spl_object_id($child)]) && $child !== $label,
        ));
    }

    private static function nextTo(HtmlNode $box, HtmlNode $item): ?HtmlNode
    {
        return $item->children[(int)array_search($box, $item->children, true) + 1] ?? null;
    }

    private static function trimAfterBox(?HtmlNode $after): void
    {
        if ($after !== null && $after->isText() && str_starts_with($after->name, ' ')) {
            $after->name = substr($after->name, 1);
        }
    }

    private function taskMark(HtmlNode $node, HtmlNode $box): string
    {
        $state = $node->attr('data-task-state');
        if ($state !== null) {
            $mark = array_search($state, Tables::TASK_STATE_ATTRIBUTE, true);
            if (is_string($mark)) {
                return $mark;
            }
            $this->context->report($node, 'import-attribute-dropped', 'Unknown task state ' . $state . ' dropped');
        }

        return $box->has('checked') || $node->attr('data-checked') === 'true' ? 'x' : ' ';
    }

    /**
     * The box that an attribute-free `<label>` leading the item holds alone, as Tiptap writes a task item.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     *
     * @return array{\MarkupCarve\Carve\Import\HtmlNode, \MarkupCarve\Carve\Import\HtmlNode}|null The label and its box.
     */
    private static function labeledBox(HtmlNode $node): ?array
    {
        $label = self::firstSolid($node->children);
        if ($label === null || !$label->isElement('label') || $label->attrs !== []) {
            return null;
        }
        $solid = array_values(array_filter($label->children, static fn (HtmlNode $c): bool => !$c->isBlank() && !self::isEmptySpan($c)));

        return count($solid) === 1 && $solid[0]->isCheckbox() ? [$label, $solid[0]] : null;
    }

    private static function isEmptySpan(HtmlNode $node): bool
    {
        return $node->isElement('span') && $node->attrs === [] && self::firstSolid($node->children) === null;
    }

    /**
     * C2-H-186: whether a run of the item reads as a paragraph (C2-M-012, C2-M-013).
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     */
    private function hasBareRun(array $nodes): bool
    {
        $solid = [];
        $text = false;
        foreach ($nodes as $node) {
            if ($node->isElement() && Elements::isBlock($node)) {
                if ($text && !Elements::isImageRun($solid)) {
                    return true;
                }
                $solid = [];
                $text = false;
            } elseif (!$node->isBlank() && !$node->isCheckbox()) {
                $solid[] = $node;
                $text = $text || !(Elements::isRaw($node) || (!$this->context->rawHtml && Elements::isRawSpan($node)));
            }
        }

        return $text && !Elements::isImageRun($solid);
    }

    /**
     * After a labeled box, an attribute-free `<div>` is the item body.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     */
    private static function bodyDiv(array $nodes): ?HtmlNode
    {
        $body = self::firstSolid($nodes);

        return $body !== null && $body->isElement('div') && $body->attrs === [] ? $body : null;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\HtmlNode $body
     *
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private static function withoutBodyDiv(array $nodes, HtmlNode $body): array
    {
        $at = (int)array_search($body, $nodes, true);

        return [...array_slice($nodes, 0, $at), ...$body->children, ...array_slice($nodes, $at + 1)];
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     */
    private static function firstSolid(array $nodes): ?HtmlNode
    {
        foreach ($nodes as $child) {
            if (!$child->isBlank()) {
                return $child;
            }
        }

        return null;
    }

    /**
     * C2-M-032: the editor markers of a task item, Tiptap's `data-checked` state and `data-type`.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     *
     * @return array<string>
     */
    private static function taskMarkers(HtmlNode $node): array
    {
        $checked = $node->attr('data-checked');

        return [
            ...($checked === 'true' || $checked === 'false' ? ['data-checked'] : []),
            ...($node->attr('data-type') === 'taskItem' ? ['data-type'] : []),
        ];
    }

    /**
     * C2-M-032: the declaration `list-style: none` that a render gives a task item is not kept.
     *
     * @param array<string, mixed> $mapped
     *
     * @return array<string, mixed>
     */
    private static function withoutStyle(array $mapped): array
    {
        $attrs = J::attrs($mapped);
        if (!isset($attrs['keyValues'])) {
            return $mapped;
        }
        $pairs = J::pairs($attrs);
        $out = [];
        foreach ($pairs as [$key, $value]) {
            if ($key === 'style' && $value === 'list-style: none') {
                continue;
            }
            $out[] = $key === 'style' && str_starts_with($value, 'list-style: none; ') ? [$key, substr($value, 18)] : [$key, $value];
        }
        $attrs['keyValues'] = $out;
        $mapped['attrs'] = $attrs;

        return Attrs::withoutKeys($mapped, []);
    }

    /**
     * C2-M-116: an item or description left with no block holds the empty line comment of `- %%`.
     *
     * @param array<array<string, mixed>> $blocks
     *
     * @return array<array<string, mixed>>
     */
    private static function body(array $blocks): array
    {
        return $blocks === [] ? [self::EMPTY_COMMENT] : $blocks;
    }

    /**
     * C2-M-036, C2-M-070.
     *
     * @return array<array<string, mixed>>
     */
    public function definitionList(HtmlNode $node): array
    {
        $children = $this->entries($node->children, false);
        if ($children === []) {
            $this->context->report($node, 'import-structure-repaired', 'Description list with no entry dropped');

            return [];
        }
        if ($children[0]['type'] === 'definition_description') {
            return $this->repairLeadingDescriptions($node, $children);
        }

        return [['type' => 'definition_list', 'children' => $children] + Attrs::of($node, $this->context)];
    }

    /**
     * The original dd nodes after permitted div groups were flattened, for precise repair diagnostics.
     *
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param int $count
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $found
     * @param bool $inGroup
     */
    private static function leadingDescriptions(array $nodes, int $count, array &$found, bool $inGroup = false): void
    {
        foreach ($nodes as $child) {
            if (count($found) === $count) {
                return;
            }
            if ($child->isElement('dd')) {
                $found[] = $child;
            } elseif ($child->isElement('div') && !$inGroup) {
                self::leadingDescriptions($child->children, $count, $found, true);
            }
        }
    }

    /**
     * An orphan has no native description-list entry. Its body precedes the remaining list as sibling blocks.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<array<string, mixed>> $children
     *
     * @return array<array<string, mixed>>
     */
    private function repairLeadingDescriptions(HtmlNode $node, array $children): array
    {
        $firstTerm = null;
        for ($index = 0, $length = count($children); $index < $length; $index++) {
            if ($children[$index]['type'] === 'definition_term') {
                $firstTerm = $index;

                break;
            }
        }
        $count = $firstTerm ?? count($children);
        $origins = [];
        self::leadingDescriptions($node->children, $count, $origins);
        $blocks = [];
        for ($index = 0; $index < $count; $index++) {
            $entry = $children[$index];
            $this->context->report($origins[$index] ?? $node, 'import-structure-repaired', 'Leading description without a term unwrapped');
            $mapped = array_intersect_key($entry, array_flip(['attrs', 'lang', 'dir']));
            if ($mapped === []) {
                if (is_array($entry['children'] ?? null)) {
                    foreach ($entry['children'] as $block) {
                        if (is_array($block)) {
                            $blocks[] = $block;
                        }
                    }
                }
            } else {
                $blocks[] = ['type' => 'div', 'children' => $entry['children']] + $mapped;
            }
        }
        if ($firstTerm !== null) {
            $blocks[] = ['type' => 'definition_list', 'children' => array_slice($children, $firstTerm)];
        }
        $mapped = Attrs::of($node, $this->context);

        return $mapped === [] ? $blocks : [['type' => 'div', 'children' => $blocks] + $mapped];
    }

    /**
     * C2-M-036: a group of terms and descriptions has no place for the attributes of its `<div>`.
     */
    private function reportGroupAttributes(HtmlNode $group): void
    {
        foreach ($group->attrs as $name => $value) {
            $name = (string)$name;
            if (!Attrs::isCarrier($name) && Attrs::dropped($name, $value) === null) {
                $this->context->report($group, 'import-attribute-dropped', 'Attribute ' . $name . ' of a description list group dropped');
            }
        }
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param bool $inGroup
     *
     * @return array<array<string, mixed>>
     */
    private function entries(array $nodes, bool $inGroup): array
    {
        $out = [];
        foreach ($nodes as $child) {
            if ($child->isElement('dt')) {
                $term = ['type' => 'definition_term', 'children' => $this->blocks->inline->children($child)];
                $term += Attrs::of($child, $this->context);
                if ($term['children'] === [] && $this->context->throughHub) {
                    $term['children'][] = self::EMPTY_COMMENT;
                }
                array_push($out, ...$this->blocks->withContent($term, $child));
            } elseif ($child->isElement('dd')) {
                $out[] = ['type' => 'definition_description', 'children' => self::body($this->blocks->blocks($child))]
                    + Attrs::of($child, $this->context);
            } elseif ($child->isElement('div') && !$inGroup) {
                $this->reportGroupAttributes($child);
                array_push($out, ...$this->entries($child->children, true));
            } elseif (!$child->isBlank() && !$child->isComment()) {
                $this->context->report($child, 'import-structure-repaired', 'Non-entry child of a description list dropped');
            }
        }

        return $out;
    }
}
