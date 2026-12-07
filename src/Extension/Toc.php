<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * Internal: `carve.toc` and `carve.tocPlacement` with their renderer, the same in both channels (C2-X-052).
 *
 * @internal
 */
final class Toc
{
    /**
     * @var string
     */
    public const TOC = 'carve.toc';

    /**
     * @var string
     */
    public const PLACEMENT = 'carve.tocPlacement';

    /**
     * @var array<string, true>
     */
    private const WINDOW_KEYS = ['depth' => true, 'from' => true, 'to' => true];

    /**
     * carve#7241: the 0.1 output budget of repeated placements, a floor and a multiple of the input bytes.
     *
     * @var int
     */
    private const BUDGET_BYTES = 1_000_000;

    /**
     * @var int
     */
    private const BUDGET_FACTOR = 8;

    public static function clamp(?int $value, int $fallback = 1): int
    {
        return $value === null ? $fallback : min(6, max(1, $value));
    }

    /**
     * @param int $minLevel
     * @param int $maxLevel
     * @param bool $ordered
     * @param string $cssClass
     * @param bool $bottom
     * @param array<string, mixed> $props
     *
     * @return \MarkupCarve\Carve\Extension\ExtensionDefinition
     */
    public static function tableOfContents(
        int $minLevel,
        int $maxLevel,
        bool $ordered,
        string $cssClass,
        bool $bottom,
        array $props,
    ): ExtensionDefinition {
        $run = static function (Node $view) use ($minLevel, $maxLevel, $ordered, $cssClass, $bottom, $props): Node {
            $entries = [];
            foreach ($view->children ?? [] as $node) {
                $level = $node->f['level'] ?? 0;
                if ($node->type !== 'heading' || $level < $minLevel || $level > $maxLevel) {
                    continue;
                }
                $found = self::entry($node);
                if ($found !== null) {
                    $entries[] = $found;
                }
            }
            $list = self::entryList($entries, $ordered);
            if ($list === null) {
                return $view;
            }
            NavTree::declare($view, self::TOC, ['list']);
            $toc = new Node('block_extension', []);
            $toc->f['name'] = self::TOC;
            $toc->f['version'] = '1';
            $toc->f['attrs'] = Apparatus::attrs(classes: [$cssClass]);
            $toc->f['slots'] = ['list' => [$list]];
            $toc->f['fallback'] = [Extensions::copy($list)];
            if ($props !== []) {
                $toc->f['props'] = $props;
            }
            $view->children = $bottom ? [...($view->children ?? []), $toc] : [$toc, ...($view->children ?? [])];

            return $view;
        };

        return new ExtensionDefinition(
            self::TOC,
            '1',
            ['list'],
            renderer: new ClosureRenderer(self::renderToc(...)),
            buildTimeRenderer: new ClosureRenderer(self::renderToc(...)),
            documentTransform: new EngineViewTransform($run),
        );
    }

    public static function placement(): ExtensionDefinition
    {
        $run = static function (Node $view): Node {
            $entries = [];
            $directives = 0;
            NavTree::visit($view, static function (Node $node, array $ancestors) use (&$entries, &$directives): void {
                if ($node->type === 'directive' && ($node->f['kind'] ?? null) === 'toc') {
                    $directives++;
                }
                // carve#6531: the placed table lists the headings a section wraps, as tableOfContents does.
                if ($node->type !== 'heading' || count($ancestors) > 1) {
                    return;
                }
                $found = self::entry($node);
                if ($found !== null) {
                    $entries[] = $found;
                }
            }, false);
            if ($directives === 0) {
                return $view;
            }
            NavTree::declare($view, self::PLACEMENT, ['title', 'body', 'list']);
            $source = $view->layout['transformSource'] ?? null;
            $source = is_string($source) ? $source : null;
            $rewrite = self::placementRewrite($entries, $directives, self::budget($view, $directives, $source), $source);
            NavTree::rewrite($view, $rewrite, false, [], false);

            return $view;
        };

        return new ExtensionDefinition(
            self::PLACEMENT,
            '1',
            ['title', 'body', 'list'],
            renderer: new ClosureRenderer(self::renderPlacement(...)),
            buildTimeRenderer: new ClosureRenderer(self::renderPlacement(...)),
            documentTransform: new EngineViewTransform($run),
        );
    }

    /**
     * The entry bytes all placements of `$view` may write. One placement cannot amplify its headings across the
     * document; repeated ones need an independent upper bound because a supplied tree may claim any srcByteLength.
     */
    private static function budget(Node $view, int $directives, ?string $source): int
    {
        $srcBytes = is_int($view->f['srcByteLength'] ?? null) ? $view->f['srcByteLength'] : 0;
        // carve-js caps by the JSON of its view, which holds the positions of a parsed source.
        $sourceBytes = $directives === 1 || $srcBytes * self::BUDGET_FACTOR <= self::BUDGET_BYTES
            ? $srcBytes : min($srcBytes, strlen(TreeEncoder::json($view, $source)));

        return max(self::BUDGET_BYTES, self::BUDGET_FACTOR * $sourceBytes);
    }

    /**
     * @param array<array{level: int, id: string, text: array<\MarkupCarve\Carve\Node>}> $entries
     * @param int $directives
     * @param int $budget
     * @param string|null $source
     *
     * @return \Closure(\MarkupCarve\Carve\Node, array<\MarkupCarve\Carve\Node>): (array<\MarkupCarve\Carve\Node>|null)
     */
    private static function placementRewrite(array $entries, int $directives, int $budget, ?string $source): Closure
    {
        $positions = $source === null ? null : TreeEncoder::positions($source);
        $plans = [];
        $openLevels = [];
        $rewrite = static function (
            Node $node,
            array $ancestors,
        ) use (
            &$rewrite,
            &$plans,
            &$budget,
            &$openLevels,
            $entries,
            $directives,
            $positions,
        ): ?array {
            if ($node->type === 'heading' && count($ancestors) === 1) {
                $level = $node->f['level'] ?? 1;
                self::openLevel($openLevels, is_int($level) ? $level : 1);
            }
            if ($node->type !== 'directive' || ($node->f['kind'] ?? null) !== 'toc') {
                return null;
            }
            // The authored body renders before this nav. Transform nested placements first, then charge this one.
            $fallbackBody = array_map(Extensions::copy(...), $node->children ?? []);
            NavTree::rewrite($node, $rewrite, false, $ancestors, false);
            [$minLevel, $maxLevel] = self::window(NavTree::attrs($node));
            $plan = $plans[$minLevel * 10 + $maxLevel] ??= self::plan($entries, $minLevel, $maxLevel, $directives > 1);
            $cost = $plan['cost'] + 2 * (count($openLevels) + count($ancestors) - 1) * $plan['entries']
                + self::authoredCost($node, $positions);
            $included = $plan['list'] !== null && $cost <= $budget;
            if ($included) {
                $budget -= $cost;
            }

            return [self::place($node, $included ? $plan['list'] : null, $fallbackBody)];
        };

        return $rewrite;
    }

    /**
     * @param array<int> $openLevels
     * @param int $level
     */
    private static function openLevel(array &$openLevels, int $level): void
    {
        $top = count($openLevels) - 1;
        while ($top >= 0 && $openLevels[$top] >= $level) {
            array_pop($openLevels);
            $top--;
        }
        $openLevels[] = $level;
    }

    /**
     * The budget an authored directive's attributes, title and label take, measured as the directive spells them.
     */
    private static function authoredCost(Node $directive, ?TreeEncoder $positions): int
    {
        $attrs = NavTree::attrs($directive);
        $title = $directive->f['title'] ?? null;
        $label = $directive->f['groupLabel'] ?? null;
        if ($attrs === null && !is_array($title) && $label === null) {
            return 0;
        }

        return 6 * self::jsonLength([$attrs, $title, $label], $positions);
    }

    /**
     * @return array{level: int, id: string, text: array<\MarkupCarve\Carve\Node>}|null
     */
    private static function entry(Node $heading): ?array
    {
        $id = NavTree::headingId($heading);
        $level = $heading->f['level'] ?? 1;

        if ($id === null) {
            return null;
        }

        return ['level' => is_int($level) ? $level : 1, 'id' => $id, 'text' => NavTree::derivedInlines($heading->children ?? [])];
    }

    private static function emptyList(bool $ordered): Node
    {
        $list = new Node('list', []);
        $list->f['marker'] = $ordered ? ['kind' => 'ordered', 'style' => '1', 'delimiter' => '.'] : ['kind' => 'bullet', 'char' => '-'];
        $list->f['spacing'] = 'tight';

        return $list;
    }

    /**
     * A deeper entry nests under the item before it; a shallower one closes the lists deeper than it.
     *
     * @param array<array{level: int, id: string, text: array<\MarkupCarve\Carve\Node>}> $entries
     * @param bool $ordered
     */
    private static function entryList(array $entries, bool $ordered): ?Node
    {
        if ($entries === []) {
            return null;
        }
        $root = self::emptyList($ordered);
        $levels = [$entries[0]['level']];
        $lists = [$root];
        foreach ($entries as $item) {
            $top = count($lists) - 1;
            $items = $lists[$top]->children ?? [];
            $last = $items[count($items) - 1] ?? null;
            if ($last !== null && $item['level'] > $levels[$top]) {
                $nested = self::emptyList($ordered);
                $last->children = [...($last->children ?? []), $nested];
                $levels[] = $item['level'];
                $lists[] = $nested;
                $top++;
            } elseif ($last !== null) {
                while ($top > 0 && $item['level'] <= $levels[$top - 1]) {
                    array_pop($levels);
                    array_pop($lists);
                    $top--;
                }
                $levels[$top] = $item['level'];
            }
            $link = NavTree::link('#' . $item['id'], $item['text']);
            $lists[$top]->children = [...($lists[$top]->children ?? []), new Node('list_item', [new Node('paragraph', [$link])])];
        }

        return $root;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function window(?Attrs $attrs): array
    {
        $value = static function (string $name) use ($attrs): ?int {
            foreach ($attrs->pairs ?? [] as [$key, $raw]) {
                if ($key === $name) {
                    return preg_match('/^\s*[+-]?\d+/', $raw, $m) === 1 ? (int)$m[0] : null;
                }
            }

            return null;
        };
        $from = $value('from');
        $to = $value('to');
        if ($from !== null || $to !== null) {
            $low = self::clamp($from);
            $high = self::clamp($to, 6);

            return $low <= $high ? [$low, $high] : [$high, $low];
        }

        return [1, self::clamp($value('depth'), 6)];
    }

    /**
     * @param \MarkupCarve\Carve\Node $directive
     * @param \MarkupCarve\Carve\Node|null $list The generated list, or null when there is none or the budget is spent.
     * @param array<\MarkupCarve\Carve\Node> $fallbackBody
     *
     * @return \MarkupCarve\Carve\Node
     */
    private static function place(Node $directive, ?Node $list, array $fallbackBody): Node
    {
        $attrs = NavTree::attrs($directive);
        $body = $directive->children ?? [];
        $title = is_array($directive->f['title'] ?? null) ? PlainText::nodes($directive->f['title']) : null;
        $fallback = [];
        if ($title !== null) {
            $fallback[] = new Node('paragraph', [new Node('strong', array_map(Extensions::copy(...), $title))]);
        }
        array_push($fallback, ...$fallbackBody);
        // Both the registered renderer and the renderer-free fallback read the same bounded list slot.
        if ($list !== null) {
            $fallback[] = $list;
        }
        $label = $directive->f['groupLabel'] ?? null;
        $slots = ['body' => $body, 'list' => $list === null ? [] : [$list]];
        if ($title !== null) {
            $slots['title'] = $title;
        }
        $node = Node::at('block_extension', $directive->start, $directive->end);
        $node->children = [];
        $node->f['name'] = self::PLACEMENT;
        $node->f['version'] = '1';
        $own = Apparatus::attrs(
            $attrs?->id,
            ['toc', ...array_values(array_filter($attrs->classes ?? [], static fn (string $c): bool => $c !== 'toc'))],
            array_values(array_filter($attrs->pairs ?? [], static fn (array $p): bool => !isset(self::WINDOW_KEYS[$p[0]]))),
        );
        $node->f['attrs'] = $own;
        $node->f['slots'] = $slots;
        $node->f['fallback'] = $fallback;
        if (is_string($label)) {
            $node->f['props'] = ['label' => $label];
        }

        return $node;
    }

    /**
     * @param array<array{level: int, id: string, text: array<\MarkupCarve\Carve\Node>}> $entries
     * @param bool $repeated
     * @param int $maxLevel
     * @param int $minLevel
     *
     * @return array{list: \MarkupCarve\Carve\Node|null, cost: int, entries: int}
     */
    private static function plan(array $entries, int $minLevel, int $maxLevel, bool $repeated): array
    {
        $selected = array_values(array_filter(
            $entries,
            static fn (array $e): bool => $e['level'] >= $minLevel && $e['level'] <= $maxLevel,
        ));
        $list = self::entryList($selected, false);
        // Positions do not render in the generated list. Six times the JSON length covers HTML entity expansion.
        $cost = $list === null || !$repeated ? 0 : self::simpleListCost($selected, $minLevel) ?? 6 * self::jsonLength($list) + 512;

        return ['list' => $list, 'cost' => $cost, 'entries' => count($selected)];
    }

    /**
     * @param array<array{level: int, id: string, text: array<\MarkupCarve\Carve\Node>}> $entries
     * @param int $minLevel
     */
    private static function simpleListCost(array $entries, int $minLevel): ?int
    {
        $cost = 64;
        $previous = 0;
        foreach ($entries as $item) {
            if (preg_match('/^[A-Za-z0-9_-]*$/', $item['id']) !== 1) {
                return null;
            }
            $text = '';
            foreach ($item['text'] as $inline) {
                $value = $inline->f['value'] ?? null;
                if (
                    $inline->type !== 'text' || !is_string($value) || preg_match('/^[A-Za-z0-9 _]*$/', $value) !== 1
                    || array_diff_key($inline->f, ['value' => true, 'segments' => true]) !== []
                ) {
                    return null;
                }
                $text .= $value;
            }
            // Link and item tags, one line break, and indentation at this heading's list level.
            $cost += strlen($item['id']) + strlen($text) + 42 + 2 * ($item['level'] - $minLevel);
            if ($previous !== 0 && $item['level'] > $previous) {
                $cost += 30; // a nested list opens and closes
            }
            $previous = $item['level'];
        }

        return $cost;
    }

    /**
     * The bytes of the JSON of `$value`, the measure of authored content in the placement budget. Without `$positions`
     * it leaves out positions and segments; with them it keeps both, as the authored directive spells them.
     *
     * @param mixed $value
     * @param \MarkupCarve\Carve\Json\TreeEncoder|null $positions
     */
    private static function jsonLength(mixed $value, ?TreeEncoder $positions = null): int
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

        return strlen((string)json_encode(self::plain($value, $positions !== null, $positions), $flags));
    }

    /**
     * @param mixed $value
     * @param bool $authored
     * @param \MarkupCarve\Carve\Json\TreeEncoder|null $positions
     */
    private static function plain(mixed $value, bool $authored, ?TreeEncoder $positions): mixed
    {
        if ($value instanceof Node) {
            $out = ['type' => $value->type];
            foreach ($value->f as $key => $field) {
                if ($key !== 'pos' && ($authored || $key !== 'segments')) {
                    $out[$key] = self::plain($field, $authored, $positions);
                }
            }
            if ($value->children !== null) {
                $out['children'] = self::plain($value->children, $authored, $positions);
            }
            if ($positions !== null && $value->start >= 0 && $value->end >= $value->start && $value->file === null) {
                $out['pos'] = $positions->position(($value->start << 32) | $value->end);
            }

            return $out;
        }
        if ($value instanceof Attrs) {
            return array_filter(['id' => $value->id, 'classes' => $value->classes, 'keyValues' => $value->pairs]);
        }

        return is_array($value) ? array_map(static fn ($v) => self::plain($v, $authored, $positions), $value) : $value;
    }

    private static function navName(RenderHost $host, BlockExtension $node): string
    {
        $authored = AuthorAttrs::value($node->attrs, 'aria-label') !== null
            || AuthorAttrs::value($node->attrs, 'aria-labelledby') !== null;
        $label = $host->label('tocNav', 'Table of contents');

        return $authored || $label === '' ? '' : ' aria-label="' . RenderHost::escapeAttribute($label) . '"';
    }

    public static function renderToc(TypedNode $node, RenderHost $host): string
    {
        if (!$node instanceof BlockExtension) {
            return '';
        }
        $list = NavTree::indent(($host->blocks)($node->slots?->items['list'] ?? []), $host->blockDepth + 1);
        $close = str_repeat('  ', $host->blockDepth);
        if (self::flag($node, 'collapsible')) {
            $summary = (new Props($node->props))->string('summary') ?? 'Table of Contents';
            $head = NavTree::indent('<summary>' . RenderHost::escapeText($summary) . '</summary>', $host->blockDepth + 1);

            return '<details' . $host->attributes($node) . (self::flag($node, 'open') ? ' open' : '') . ">\n"
                . $head . "\n" . $list . "\n" . $close . '</details>';
        }

        return '<nav' . $host->attributes($node) . self::navName($host, $node) . ">\n" . $list . "\n" . $close . '</nav>';
    }

    public static function renderPlacement(TypedNode $node, RenderHost $host): string
    {
        if (!$node instanceof BlockExtension) {
            return '';
        }
        $slots = $node->slots->items ?? [];
        $body = $slots['body'] ?? [];
        $list = $slots['list'] ?? [];
        [$head, $name] = self::placementHead($node, $slots['title'] ?? [], $host);
        $inner = $head . ($list === [] ? '' : ($host->blocks)($list));
        $close = str_repeat('  ', $host->blockDepth);
        if ($inner !== '') {
            $inner = "\n" . NavTree::indent((string)preg_replace('/\n$/u', '', $inner), $host->blockDepth + 1) . "\n" . $close;
        }
        $nav = '<nav' . $host->attributes($node) . $name . '>' . $inner . '</nav>';

        return $body === [] ? $nav : ltrim(NavTree::indent(($host->blocks)($body), $host->blockDepth)) . "\n" . $close . $nav;
    }

    private static function flag(BlockExtension $node, string $key): bool
    {
        $decoded = $node->props === null ? null : json_decode($node->props->json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) && ($decoded[$key] ?? false) === true;
    }

    /**
     * The title and label lines of a placed table, and the attribute that names its nav.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\BlockExtension $node
     * @param array<\MarkupCarve\Carve\Ast\Node> $title
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     *
     * @return array{0: string, 1: string}
     */
    private static function placementHead(BlockExtension $node, array $title, RenderHost $host): array
    {
        $head = '';
        $name = self::navName($host, $node);
        if ($title !== []) {
            $id = $name === '' ? '' : ($host->nextId)('toc-title');
            if ($id !== '') {
                $name = ' aria-labelledby="' . $host->attribute('aria-labelledby', $id) . '"';
            }
            $head .= '<p class="admonition-title"' . ($id === '' ? '' : ' id="' . $host->attribute('id', $id) . '"') . '>'
                . ($host->inlines)($title) . "</p>\n";
        }
        $label = (new Props($node->props))->string('label');
        if ($label !== null && $label !== '') {
            $head .= '<p class="div-label">' . RenderHost::escapeText($label) . "</p>\n";
        }

        return [$head, $name];
    }
}
