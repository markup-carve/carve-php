<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Snippet\Expander;
use UnexpectedValueException;

/**
 * @phpstan-type DiffNode array{
 *     type:string,children?:list<DiffNode>,caption?:DiffNode,value?:string,kind?:string,level?:int,span?:mixed,
 *     task?:array<string, string>,key?:string,name?:string,
 * }
 * @phpstan-type Step array{kind:'same'|'pair',old:DiffNode,next:DiffNode}|array{kind:'old',old:DiffNode}|array{kind:'new',next:DiffNode}
 *
 * @internal
 */
final class DiffRenderer
{
    /**
     * Live attributes that must keep canonical values.
     *
     * @var string
     */
    private const LIVE_ATTRIBUTE = '/(\s)(id|name|href|for|aria-labelledby|aria-describedby|'
        . 'aria-controls|aria-owns|headers)=(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i';

    /**
     * HTML tag scanner that accepts quoted attributes.
     *
     * @var string
     */
    private const HTML_TAG = '~</?[A-Za-z](?:[^>"\']|"[^"]*"|\'[^\']*\')*>~';

    /**
     * Live attribute names in the after render.
     *
     * @var list<string>
     */
    private const LIVE_NAMES = [
        'id', 'name', 'href', 'for', 'aria-labelledby', 'aria-describedby',
        'aria-controls', 'aria-owns', 'headers',
    ];

    private DiffDefinitions $oldDefinitions;

    private DiffDefinitions $nextDefinitions;

    private ?bool $definitionsDiffer = null;

    private DiffItemBlocks $items;

    /**
     * Hold both render views and the options for this diff call.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param array<string, mixed> $options
     */
    private function __construct(private array $old, private array $next, private array $options)
    {
        $this->oldDefinitions = new DiffDefinitions($old);
        $this->nextDefinitions = new DiffDefinitions($next);
        $this->items = new DiffItemBlocks($this->innerFragment(...), $this->blockSteps(...));
    }

    /**
     * Render a readable diff between two trees.
     *
     * @param \MarkupCarve\Carve\Node $before
     * @param \MarkupCarve\Carve\Node $after
     * @param array<string, mixed> $options
     */
    public static function render(Node $before, Node $after, array $options): string
    {
        $old = self::readView($before, $options);
        $next = self::readView($after, $options);
        if (self::equal($old, $next)) {
            return Carve::render($after, $options);
        }
        $diff = new self($old, $next, $options);
        $html = $diff->documentSteps($old['children'] ?? [], $next['children'] ?? []);
        $notes = $diff->diffNotes();
        if ($notes !== '') {
            $html .= ($html === '' ? '' : "\n") . $notes;
        }

        return $diff->reconcile($html, Carve::render($after, $options));
    }

    /**
     * Read the resolved view and validate the recursive slots consumed by the diff.
     *
     * @phpstan-return DiffNode
     *
     * @param \MarkupCarve\Carve\Node $source
     * @param array<string, mixed> $options
     *
     * @return array<mixed>
     */
    private static function readView(Node $source, array $options): array
    {
        $view = Carve::renderView($source, $options);
        self::dropOrigins($view);
        $value = json_decode(Carve::encodeTree($view), true, 512, JSON_THROW_ON_ERROR);
        self::validateNode($value);

        return $value;
    }

    /**
     * The render view's `origin` is not an interchange field, and HTML never reads it.
     */
    private static function dropOrigins(Node $node): void
    {
        unset($node->f['origin']);
        Expander::eachList($node, static function (array $nodes): void {
            foreach ($nodes as $child) {
                if ($child instanceof Node) {
                    self::dropOrigins($child);
                }
            }
        });
    }

    /**
     * Validate the tree shape before using it as a recursive diff node.
     *
     * @phpstan-assert DiffNode $value
     *
     * @throws \UnexpectedValueException
     */
    private static function validateNode(mixed $value): void
    {
        if (!is_array($value) || !is_string($value['type'] ?? null)) {
            throw new UnexpectedValueException('render view node is invalid');
        }
        if (isset($value['children'])) {
            if (!is_array($value['children']) || !array_is_list($value['children'])) {
                throw new UnexpectedValueException('render view children are invalid');
            }
            foreach ($value['children'] as $child) {
                self::validateNode($child);
            }
        }
        if (isset($value['caption'])) {
            self::validateNode($value['caption']);
        }
        foreach (['value', 'kind'] as $field) {
            if (isset($value[$field]) && !is_string($value[$field])) {
                throw new UnexpectedValueException('render view field is invalid');
            }
        }
        if (isset($value['level']) && !is_int($value['level'])) {
            throw new UnexpectedValueException('render view level is invalid');
        }
    }

    /**
     * normalized diff rendering step.
     *
     * @param mixed $value
     * @param bool $children
     * @param bool $text
     */
    private static function normalized(mixed $value, bool $children = true, bool $text = true): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $part) {
            if (in_array($key, ['pos', 'segments', 'srcByteLength', 'generatedId'], true)) {
                continue;
            }
            if (!$children && in_array($key, ['children', 'fallback', 'title', 'short', 'prefix', 'suffix'], true)) {
                continue;
            }
            if (!$text && $key === 'value' && ($value['type'] ?? null) === 'text') {
                continue;
            }
            $out[$key] = self::normalized($part, $children, $text);
        }

        return $out;
    }

    private static function equal(mixed $a, mixed $b): bool
    {
        return self::key($a) === self::key($b);
    }

    /**
     * C2-A-161: result fields, such as a reference link's destination, make no change.
     */
    private static function key(mixed $value, bool $children = true): mixed
    {
        return TreeEquality::normalize($children ? $value : self::normalized($value, false, false));
    }

    private static function compatible(mixed $a, mixed $b): bool
    {
        if (!is_array($a) || !is_array($b)) {
            return false;
        }

        return ($a['type'] ?? null) === ($b['type'] ?? null) && self::key($a, false) === self::key($b, false);
    }

    /**
     * Both lists as small integers, equal where `equal()` holds.
     *
     * @template T
     *
     * @param list<T> $a
     * @param list<T> $b
     *
     * @return array{list<int>, list<int>}
     */
    private static function ids(array $a, array $b): array
    {
        $table = [];
        $ids = [[], []];
        foreach ([$a, $b] as $side => $items) {
            foreach ($items as $item) {
                $value = self::key($item);
                if (is_array($value)) {
                    // `===` holds for -0.0 and 0.0, serialize() tells them apart.
                    array_walk_recursive($value, static function (string|int|float|bool|null &$leaf): void {
                        $leaf = $leaf === 0.0 ? 0.0 : $leaf;
                    });
                }
                $key = is_string($value) ? 's' . $value : 'v' . serialize($value);
                $ids[$side][] = $table[$key] ??= count($table);
            }
        }

        return $ids;
    }

    /**
     * gap diff rendering step.
     *
     * @phpstan-param list<T> $a
     * @phpstan-param list<T> $b
     *
     * @phpstan-return list<array{kind: 'same'|'pair', old: T, next: T}|array{kind: 'old', old: T}|array{kind: 'new', next: T}>
     *
     * @template T
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     * @param bool $nodes
     *
     * @return array<mixed>
     */
    private static function gap(array $a, array $b, bool $nodes): array
    {
        $out = [];
        $search = 0;
        foreach ($a as $old) {
            $match = -1;
            for ($j = $search, $n = $nodes ? count($b) : 0; $j < $n; $j++) {
                if (self::compatible($old, $b[$j])) {
                    $match = $j;

                    break;
                }
            }
            if ($match < 0) {
                $out[] = ['kind' => 'old', 'old' => $old];

                continue;
            }
            for ($j = $search; $j < $match; $j++) {
                $out[] = ['kind' => 'new', 'next' => $b[$j]];
            }
            $out[] = ['kind' => 'pair', 'old' => $old, 'next' => $b[$match]];
            $search = $match + 1;
        }
        for ($j = $search, $n = count($b); $j < $n; $j++) {
            $out[] = ['kind' => 'new', 'next' => $b[$j]];
        }

        return $out;
    }

    /**
     * align diff rendering step.
     *
     * @phpstan-param list<T> $a
     * @phpstan-param list<T> $b
     *
     * @phpstan-return list<array{kind: 'same'|'pair', old: T, next: T}|array{kind: 'old', old: T}|array{kind: 'new', next: T}>
     *
     * @template T
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     * @param bool $nodes
     *
     * @return array<mixed>
     */
    private static function align(array $a, array $b, bool $nodes = true): array
    {
        [$x, $y] = self::ids($a, $b);
        $lcs = new LcsAnchors();
        [$head, $tail] = $lcs->runs($x, $y);
        $anchors = $lcs->of($x, $y, $head, $tail);
        if ($anchors === null) {
            // C2-H-220: past the budget the items between the runs are deleted, then inserted, never paired.
            $nodes = false;
            $anchors = $lcs->runAnchors($x, $y, $head, $tail);
        }
        $out = [];
        $oi = 0;
        $ni = 0;
        foreach ($anchors as [$o, $n]) {
            if ($o > $oi || $n > $ni) {
                array_push($out, ...self::gap(array_slice($a, $oi, $o - $oi), array_slice($b, $ni, $n - $ni), $nodes));
            }
            $out[] = ['kind' => 'same', 'old' => $a[$o], 'next' => $b[$n]];
            $oi = $o + 1;
            $ni = $n + 1;
        }
        array_push($out, ...self::gap(array_slice($a, $oi), array_slice($b, $ni), $nodes));

        return $out;
    }

    /**
     * fragment diff rendering step.
     *
     * @phpstan-param DiffNode $node
     *
     * @param array<mixed> $node
     * @param bool $deleted
     * @param bool $oldLive
     * @param bool $inner A block inside an item or description: a heading there has no section wrapper.
     */
    private function fragment(array $node, bool $deleted = false, bool $oldLive = false, bool $inner = false): string
    {
        $doc = $deleted || $oldLive ? $this->old : $this->next;
        $definitions = $deleted || $oldLive ? $this->oldDefinitions : $this->nextDefinitions;
        $doc['children'] = [$node, ...$definitions->for($node)];
        $options = $deleted ? $this->oldOptions() : $this->options;
        if ($inner) {
            $options['sections'] = false;
        }
        $html = DiffMarkup::withoutNotes(Carve::render($doc, $options));

        return $deleted ? DiffMarkup::inert($html) : $html;
    }

    /**
     * A block inside an item or description, which render writes without a heading section.
     *
     * @phpstan-param DiffNode $node
     *
     * @param array<mixed> $node
     * @param bool $deleted
     */
    private function innerFragment(array $node, bool $deleted): string
    {
        return $this->fragment($node, $deleted, inner: true);
    }

    /**
     * @return array<string, mixed>
     */
    private function oldOptions(): array
    {
        $options = array_replace($this->options, [
            'rawHtml' => false,
            'roundtrip' => false,
            'sourceLines' => false,
        ]);
        $callback = $options['codeBlockRenderer'] ?? null;
        if ($callback instanceof Closure) {
            $options['codeBlockRenderer'] = static fn (Node $node, string $default): mixed => self::escapeHost($callback($node, $default));
        }
        $renderers = $options['renderers'] ?? [];
        if (is_array($renderers)) {
            foreach ($renderers as $name => $renderer) {
                if ($renderer instanceof Closure) {
                    $renderers[$name] = static fn (Node $node, mixed $host): mixed => self::escapeHost($renderer($node, $host));
                }
            }
            $options['renderers'] = $renderers;
        }

        return $options;
    }

    private static function escapeHost(mixed $value): mixed
    {
        return is_string($value) ? str_replace("\u{00A0}", '&nbsp;', htmlspecialchars($value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'))
            : $value;
    }

    /**
     * inlineFragment diff rendering step.
     *
     * @phpstan-param DiffNode $node
     *
     * @param array<mixed> $node
     * @param bool $deleted
     * @param bool $oldLive
     */
    private function inlineFragment(array $node, bool $deleted = false, bool $oldLive = false): string
    {
        if ($node['type'] === 'soft_break') {
            return "\n";
        }
        if ($node['type'] === 'text' && ($this->options['profile'] ?? 'full') === 'full') {
            return Escape::text($node['value'] ?? '');
        }

        return DiffMarkup::inside($this->fragment(['type' => 'paragraph', 'children' => [$node]], $deleted, $oldLive));
    }

    /**
     * Split text into maximal Unicode class runs.
     *
     * @phpstan-return list<string>
     *
     * @param string $text
     *
     * @return array<mixed>
     */
    private static function tokens(string $text): array
    {
        preg_match_all('/./us', $text, $matches);
        $out = [];
        $previous = -1;
        foreach ($matches[0] as $char) {
            $class = preg_match('/[\p{L}\p{N}\p{M}]/u', $char) ? 0
                : (preg_match('/\p{White_Space}/u', $char) ? 1 : (preg_match('/\p{P}/u', $char) ? 2 : 3));
            if ($class === $previous) {
                $out[array_key_last($out)] .= $char;
            } else {
                $out[] = $char;
            }
            $previous = $class;
        }

        return $out;
    }

    private function textDiff(string $old, string $next): string
    {
        $out = '';
        $removed = '';
        $added = '';
        foreach (self::align(self::tokens($old), self::tokens($next), false) as $step) {
            if ($step['kind'] === 'same') {
                $out .= DiffMarkup::mark('old', $removed) . DiffMarkup::mark('new', $added);
                $removed = $added = '';
                $out .= $this->inlineFragment(['type' => 'text', 'value' => $step['next']]);
            } elseif ($step['kind'] === 'old') {
                $removed .= $this->inlineFragment(['type' => 'text', 'value' => $step['old']], true);
            } else {
                $added .= $this->inlineFragment(['type' => 'text', 'value' => $step['next']]);
            }
        }

        return $out . DiffMarkup::mark('old', $removed) . DiffMarkup::mark('new', $added);
    }

    /**
     * pairedInline diff rendering step.
     *
     * @phpstan-param DiffNode $a
     * @phpstan-param DiffNode $b
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     */
    private function pairedInline(array $a, array $b): string
    {
        if ($a['type'] === 'text') {
            return $this->textDiff($a['value'] ?? '', $b['value'] ?? '');
        }
        if (isset($a['children'], $b['children'])) {
            return DiffMarkup::withInside($this->inlineFragment($b), $this->inlineSteps($a['children'], $b['children']));
        }

        return DiffMarkup::mark('old', $this->inlineFragment($a, true))
            . DiffMarkup::mark('new', $this->inlineFragment($b));
    }

    /**
     * inlineSteps diff rendering step.
     *
     * @phpstan-param list<DiffNode> $a
     * @phpstan-param list<DiffNode> $b
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     */
    private function inlineSteps(array $a, array $b): string
    {
        $out = '';
        foreach (self::align($a, $b) as $step) {
            $kind = $step['kind'];
            if ($kind === 'old' && isset($step['old'])) {
                $out .= DiffMarkup::mark('old', $this->inlineFragment($step['old'], true));
            } elseif ($kind === 'new' && isset($step['next'])) {
                $out .= DiffMarkup::mark('new', $this->inlineFragment($step['next']));
            } elseif ($kind === 'pair' && isset($step['old'], $step['next'])) {
                $out .= $this->pairedInline($step['old'], $step['next']);
            } elseif (isset($step['old'], $step['next'])) {
                $out .= $this->sameInline($step['old'], $step['next']);
            }
        }

        return $out;
    }

    /**
     * Equal inline nodes stay unmarked unless their renders differ; the live old render counts (C2-H-221).
     *
     * @phpstan-param DiffNode $old
     * @phpstan-param DiffNode $next
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     */
    private function sameInline(array $old, array $next): string
    {
        $before = $this->inlineFragment($old, true);
        $after = $this->inlineFragment($next);
        $same = DiffMarkup::inert($after);
        if (DiffMarkup::inert($before) === $same) {
            return $after;
        }
        if ($this->oldOnlyOptions() && DiffMarkup::inert($this->inlineFragment($old, false, true)) === $same) {
            return $after;
        }

        return DiffMarkup::mark('old', $before) . DiffMarkup::mark('new', $after);
    }

    /**
     * The old-only options (C2-H-222) change what an equal node writes.
     */
    private function oldOnlyOptions(): bool
    {
        $o = $this->options;

        return ($o['rawHtml'] ?? false) || ($o['roundtrip'] ?? false) || ($o['sourceLines'] ?? false)
            || isset($o['codeBlockRenderer']) || ($o['renderers'] ?? []) !== [];
    }

    /**
     * blockSteps diff rendering step.
     *
     * @phpstan-param list<DiffNode> $a
     * @phpstan-param list<DiffNode> $b
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     */
    private function blockSteps(array $a, array $b): string
    {
        $out = [];
        foreach (self::align($a, $b) as $step) {
            $html = $this->blockStep($step);
            if ($html !== '') {
                $out[] = $html;
            }
        }

        return implode("\n", $out);
    }

    /**
     * documentSteps diff rendering step.
     *
     * @phpstan-param list<DiffNode> $a
     * @phpstan-param list<DiffNode> $b
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     */
    private function documentSteps(array $a, array $b): string
    {
        $steps = self::align($a, $b);
        if (($this->options['sections'] ?? true) === false) {
            return implode("\n", array_filter(array_map($this->blockStep(...), $steps), static fn (string $x): bool => $x !== ''));
        }
        $out = [];
        $levels = [];
        foreach ($steps as $step) {
            if ($this->appendHeadingStep($step, $levels, $out)) {
                continue;
            }
            $html = $this->blockStep($step);
            if ($html !== '') {
                $out[] = DiffMarkup::indent($html, count($levels));
            }
        }
        while ($levels !== []) {
            array_pop($levels);
            $out[] = str_repeat('  ', count($levels)) . '</section>';
        }

        return implode("\n", $out);
    }

    /**
     * Open the after tree's heading section and mark a newly inserted heading inside it.
     *
     * @phpstan-param Step $step
     *
     * @param array<mixed> $step
     * @param list<int> $levels
     * @param list<string> $out
     */
    private function appendHeadingStep(array $step, array &$levels, array &$out): bool
    {
        $next = $step['next'] ?? null;
        if (($next['type'] ?? null) !== 'heading') {
            return false;
        }
        $html = $step['kind'] === 'new' ? $this->fragment($next) : $this->blockStep($step);
        $line = strpos($html, "\n");
        if ($line === false || !str_ends_with($html, '</section>')) {
            return false;
        }
        while ($levels !== [] && end($levels) >= ($next['level'] ?? 1)) {
            array_pop($levels);
            $out[] = str_repeat('  ', count($levels)) . '</section>';
        }
        $out[] = str_repeat('  ', count($levels)) . substr($html, 0, $line);
        $levels[] = $next['level'] ?? 1;
        $heading = substr($html, $line + 1, strrpos($html, "\n") - $line - 1);
        $heading = DiffMarkup::indent($heading, -1);
        if ($step['kind'] === 'new') {
            $heading = DiffMarkup::mark('new', $heading, true);
        }
        $out[] = DiffMarkup::indent($heading, count($levels));

        return true;
    }

    private function diffNotes(): string
    {
        $before = $this->noteSection($this->old);
        $after = $this->noteSection($this->next);

        return $before === $after ? $after : implode("\n", array_filter([
            DiffMarkup::mark('old', DiffMarkup::inert($this->noteSection($this->old, true)), true), DiffMarkup::mark('new', $after, true),
        ]));
    }

    /**
     * noteSection diff rendering step.
     *
     * @phpstan-param DiffNode $doc
     *
     * @param array<mixed> $doc
     * @param bool $deleted
     */
    private function noteSection(array $doc, bool $deleted = false): string
    {
        $html = Carve::render($doc, $deleted ? $this->oldOptions() : $this->options);
        $start = strrpos($html, '<section role="doc-endnotes"');
        if ($start === false) {
            return '';
        }
        $depth = 0;
        preg_match_all('~</?section\\b[^>]*>~', $html, $tags, PREG_OFFSET_CAPTURE, $start);
        foreach ($tags[0] as [$tag, $at]) {
            $depth += str_starts_with($tag, '</') ? -1 : 1;
            if ($depth === 0) {
                return substr($html, $start, $at + strlen($tag) - $start);
            }
        }

        return '';
    }

    /**
     * captionDiff diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param string $html
     * @param array<mixed> $old
     * @param array<mixed> $next
     */
    private function captionDiff(string $html, array $old, array $next): string
    {
        $a = $old['caption']['children'][0]['children'] ?? null;
        $b = $next['caption']['children'][0]['children'] ?? null;
        if ($a === null || $b === null) {
            return $html;
        }
        if (!preg_match('~(<(?:caption|figcaption)\\b[^>]*>)(.*?)(</(?:caption|figcaption)>)~s', $html, $match)) {
            return $html;
        }
        $content = $this->inlineSteps($a, $b);

        return str_replace($match[0], $match[1] . $content . $match[3], $html);
    }

    private function definitionsDiffer(): bool
    {
        $select = static fn (DiffDefinitions $definitions): array => array_values(array_filter(
            $definitions->all(),
            static fn (array $node): bool => $node['type'] === 'link_reference_definition',
        ));

        return $this->definitionsDiffer ??= !self::equal($select($this->oldDefinitions), $select($this->nextDefinitions));
    }

    /**
     * blockStep diff rendering step.
     *
     * @phpstan-param Step $step
     *
     * @param array<mixed> $step
     */
    private function blockStep(array $step): string
    {
        if ($step['kind'] === 'old') {
            return DiffMarkup::mark('old', $this->fragment($step['old'], true), true);
        }
        if ($step['kind'] === 'new') {
            return DiffMarkup::mark('new', $this->fragment($step['next']), true);
        }
        $old = $step['old'];
        $next = $step['next'];
        $before = $this->fragment($old, true);
        $after = $this->fragment($next);
        if ($step['kind'] === 'same' && DiffMarkup::inert($before) === DiffMarkup::inert($after)) {
            return $after;
        }
        if ($step['kind'] === 'same' && DiffMarkup::inert($this->fragment($old, false, true)) === DiffMarkup::inert($after)) {
            return $after;
        }

        return $this->pairedBlock($old, $next, $before, $after);
    }

    /**
     * pairedBlock diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param string $before
     * @param string $after
     */
    private function pairedBlock(array $old, array $next, string $before, string $after): string
    {
        if (
            in_array($next['type'], ['paragraph', 'heading', 'cell_paragraph'], true)
            && isset($old['children'], $next['children'])
        ) {
            if (str_starts_with($after, '<figure') || str_starts_with($after, '<img')) {
                return $this->captionDiff($after, $old, $next);
            }

            $body = DiffMarkup::replaceText($after, $this->inlineSteps($old['children'], $next['children']));

            return $this->captionDiff($body, $old, $next);
        }
        if ($next['type'] === 'block_quote') {
            return $this->captionDiff($this->quoteDiff($old, $next, $after), $old, $next);
        }
        if ($next['type'] === 'list') {
            return $this->listDiff($old, $next, $after);
        }
        if ($next['type'] === 'table') {
            if ($this->definitionsDiffer()) {
                return DiffMarkup::mark('old', $before, true) . "\n" . DiffMarkup::mark('new', $after, true);
            }

            return $this->captionDiff($this->tableDiff($old, $next, $after), $old, $next);
        }
        if ($next['type'] === 'definition_list') {
            if ($this->definitionsDiffer()) {
                return DiffMarkup::mark('old', $before, true) . "\n" . DiffMarkup::mark('new', $after, true);
            }

            return $this->definitionDiff($old, $next, $after);
        }

        return DiffMarkup::mark('old', $before, true) . "\n" . DiffMarkup::mark('new', $after, true);
    }

    /**
     * quoteDiff diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param string $html
     */
    private function quoteDiff(array $old, array $next, string $html): string
    {
        $a = $old['children'] ?? [];
        $b = $next['children'] ?? [];
        if (
            count($a) === 1 && count($b) === 1 && $a[0]['type'] === 'paragraph' && $b[0]['type'] === 'paragraph'
            && !str_contains($html, "\n")
        ) {
            return DiffMarkup::replaceText($html, $this->inlineSteps($a[0]['children'] ?? [], $b[0]['children'] ?? []));
        }
        $start = strpos($html, '<blockquote');
        $open = $start === false ? false : strpos($html, '>', $start);
        $close = strrpos($html, '</blockquote>');
        if ($open === false || $close === false) {
            return $html;
        }
        $body = $this->blockSteps($a, $b);
        preg_match('/(?:^|\n)( *)$/', substr($html, 0, $start), $indent);
        $level = intdiv(strlen($indent[1] ?? ''), 2);
        $inner = $body === '' ? "\n" : "\n" . DiffMarkup::indent($body, $level + 1) . "\n" . str_repeat('  ', $level);

        return substr($html, 0, $open + 1) . $inner . substr($html, $close);
    }

    /**
     * itemHtml diff rendering step.
     *
     * @phpstan-param DiffNode $item
     * @phpstan-param DiffNode $list
     *
     * @param array<mixed> $list
     * @param array<mixed> $item
     * @param bool $deleted
     * @param bool $oldLive
     */
    private function itemHtml(array $list, array $item, bool $deleted, bool $oldLive = false): string
    {
        $list['children'] = [$item];
        $html = $this->fragment($list, $deleted, $oldLive);
        $start = strpos($html, '<li');
        $end = strrpos($html, '</li>');

        // The item is kept relative to its own `<li>` column; listDiff() places it.
        return $start === false || $end === false ? '' : DiffMarkup::indent(substr($html, $start, $end + 5 - $start), -1);
    }

    /**
     * listDiff diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param string $html
     */
    private function listDiff(array $old, array $next, string $html): string
    {
        $out = [];
        foreach (self::align($old['children'] ?? [], $next['children'] ?? []) as $step) {
            $out[] = $this->listItemStep($step, $old, $next);
        }
        $first = strpos($html, '<li');
        $end = strrpos($html, '</li>');
        if ($first === false || $end === false) {
            return $html;
        }
        $head = strrpos(substr($html, 0, $first), "\n");
        $head = $head === false ? $first : $head + 1;

        return substr($html, 0, $head) . implode("\n", array_map(static fn (string $item): string => DiffMarkup::indent($item, 1), $out))
            . substr($html, $end + 5);
    }

    /**
     * Render one structural list item while keeping its li element.
     *
     * @phpstan-param Step $step
     * @phpstan-param DiffNode $old
     * @phpstan-param DiffNode $next
     *
     * @param array<mixed> $step
     * @param array<mixed> $old
     * @param array<mixed> $next
     */
    private function listItemStep(array $step, array $old, array $next): string
    {
        if ($step['kind'] === 'old') {
            return $this->items->marked('old', $step['old']['children'] ?? [], $this->itemHtml($old, $step['old'], true));
        }
        $after = $this->itemHtml($next, $step['next'], false);
        if ($step['kind'] === 'new') {
            return $this->items->marked('new', $step['next']['children'] ?? [], $after);
        }
        if ($step['kind'] === 'same' && DiffMarkup::inert($this->itemHtml($old, $step['old'], false, true)) === DiffMarkup::inert($after)) {
            return $after;
        }

        return $this->pairedItem($step['old'], $step['next'], $after);
    }

    /**
     * C2-H-221: a paired item of one paragraph each compares its text; any other is compared block by block.
     *
     * @phpstan-param DiffNode $old
     * @phpstan-param DiffNode $next
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param string $after
     */
    private function pairedItem(array $old, array $next, string $after): string
    {
        $left = $old['children'] ?? [];
        $right = $next['children'] ?? [];
        $a = $left[0] ?? null;
        $b = $right[0] ?? null;
        if (count($left) === 1 && count($right) === 1 && ($a['type'] ?? '') === 'paragraph' && ($b['type'] ?? '') === 'paragraph') {
            $text = $this->inlineSteps($a['children'] ?? [], $b['children'] ?? []);

            return DiffMarkup::replaceItemText($after, $text, isset($next['task']));
        }

        return $this->items->paired($left, $right, $after);
    }

    /**
     * rowHtml diff rendering step.
     *
     * @phpstan-param DiffNode $group
     * @phpstan-param DiffNode $row
     * @phpstan-param DiffNode $table
     *
     * @param array<mixed> $table
     * @param array<mixed> $group
     * @param array<mixed> $row
     * @param bool $deleted
     */
    private function rowHtml(array $table, array $group, array $row, bool $deleted): string
    {
        $group['children'] = [$row];
        foreach ($table['children'] ?? [] as $i => $part) {
            if ($part['type'] === $group['type']) {
                $table['children'][$i] = $group;
            }
        }
        $html = $this->fragment($table, $deleted);
        $tag = match ($group['type']) {
            'table_head' => 'thead', 'table_foot' => 'tfoot', default => 'tbody',
        };
        $section = strpos($html, '<' . $tag);
        $start = $section === false ? false : strpos($html, '<tr', $section);
        $end = $start === false ? false : strpos($html, '</tr>', $start);

        return $start === false || $end === false ? '' : substr($html, $start, $end + 5 - $start);
    }

    /**
     * tableDiff diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param string $html
     */
    private function tableDiff(array $old, array $next, string $html): string
    {
        foreach (['table_head' => 'thead', 'table_body' => 'tbody', 'table_foot' => 'tfoot'] as $type => $tag) {
            $a = $this->group($old, $type);
            $b = $this->group($next, $type);
            if ($a === null && $b === null) {
                continue;
            }
            $rows = [];
            foreach (self::align($a['children'] ?? [], $b['children'] ?? []) as $step) {
                $rows[] = $this->rowStep($step, $old, $next, $a ?? ['type' => $type], $b ?? ['type' => $type]);
            }
            $replacement = '<' . $tag . ">\n" . implode("\n", array_map(
                static fn (string $row): string => DiffMarkup::indent($row, 2),
                $rows,
            )) . "\n  </" . $tag . '>';
            $html = $b !== null ? (preg_replace('~<' . $tag . '\\b[^>]*>.*?</' . $tag . '>~s', $replacement, $html, 1) ?? $html)
                : $this->insertTableGroup($html, $type, $replacement);
        }

        return $html;
    }

    private function insertTableGroup(string $html, string $type, string $replacement): string
    {
        $anchor = $type === 'table_head' ? '~<(?:tbody|tfoot)\b~' : ($type === 'table_body' ? '~<tfoot\b~' : '~</table>~');
        $at = preg_match($anchor, $html, $found, PREG_OFFSET_CAPTURE) ? $found[0][1] : strpos($html, '</table>');
        if ($at === false) {
            return $html;
        }
        $line = strrpos(substr($html, 0, $at), "\n");
        $line = $line === false ? 0 : $line + 1;
        if (trim(substr($html, $line, $at - $line)) === '') {
            $at = $line;
        }

        return substr($html, 0, $at) . '  ' . $replacement . "\n" . substr($html, $at);
    }

    /**
     * group diff rendering step.
     *
     * @phpstan-param DiffNode $table
     *
     * @phpstan-return DiffNode|null
     *
     * @param array<mixed> $table
     * @param string $type
     *
     * @return array<mixed>|null
     */
    private function group(array $table, string $type): ?array
    {
        foreach ($table['children'] ?? [] as $child) {
            if ($child['type'] === $type) {
                return $child;
            }
        }

        return null;
    }

    /**
     * rowStep diff rendering step.
     *
     * @phpstan-param DiffNode $a
     * @phpstan-param DiffNode $b
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     * @phpstan-param Step $step
     *
     * @param array<mixed> $step
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param array<mixed> $a
     * @param array<mixed> $b
     */
    private function rowStep(array $step, array $old, array $next, array $a, array $b): string
    {
        $before = isset($step['old']) ? $this->rowHtml($old, $a, $step['old'], true) : '';
        $after = isset($step['next']) ? $this->rowHtml($next, $b, $step['next'], false) : '';
        if ($step['kind'] === 'same') {
            return $after;
        }
        if ($step['kind'] === 'pair') {
            return $this->pairedRow($step['old'], $step['next'], $before, $after);
        }
        $kind = $step['kind'];
        $target = $kind === 'old' ? $before : $after;

        return preg_replace_callback(
            '~(<t[dh]\\b[^>]*>)(.*?)(</t[dh]>)~s',
            static fn (array $m): string => $m[1] . DiffMarkup::mark($kind, $m[2]) . $m[3],
            $target,
        ) ?? $target;
    }

    /**
     * pairedRow diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param string $before
     * @param string $after
     */
    private function pairedRow(array $old, array $next, string $before, string $after): string
    {
        preg_match_all('~<t[dh]\\b[^>]*>.*?</t[dh]>~s', $before, $oldTags);
        preg_match_all('~<t[dh]\\b[^>]*>.*?</t[dh]>~s', $after, $nextTags);
        $a = array_values(array_filter($old['children'] ?? [], static fn (array $cell): bool => !isset($cell['span'])));
        $b = array_values(array_filter($next['children'] ?? [], static fn (array $cell): bool => !isset($cell['span'])));
        if (count($a) !== count($oldTags[0]) || count($b) !== count($nextTags[0])) {
            return $after;
        }
        $parts = [];
        $oi = $ni = 0;
        foreach (self::align($a, $b) as $step) {
            $left = isset($step['old']) ? $oldTags[0][$oi++] : '';
            $right = isset($step['next']) ? $nextTags[0][$ni++] : '';
            $parts[] = $this->cellStep($step, $left, $right);
        }
        $start = strpos($after, '<td');
        if ($start === false) {
            $start = strpos($after, '<th');
        }
        $lastTag = end($nextTags[0]);
        $end = $lastTag === false ? false : strrpos($after, $lastTag);

        return $start === false || $end === false ? $after
            : substr($after, 0, $start) . implode('', $parts) . substr($after, $end + strlen($lastTag));
    }

    /**
     * Mark a table cell's content while retaining its required cell element.
     *
     * @phpstan-param Step $step
     *
     * @param array<mixed> $step
     * @param string $left
     * @param string $right
     */
    private function cellStep(array $step, string $left, string $right): string
    {
        if ($step['kind'] === 'old' || $step['kind'] === 'new') {
            $target = $step['kind'] === 'old' ? $left : $right;

            return DiffMarkup::withInside($target, DiffMarkup::mark($step['kind'], DiffMarkup::inside($target)));
        }
        if ($step['kind'] === 'same' && DiffMarkup::inert($left) === DiffMarkup::inert($right)) {
            return $right;
        }
        $oldText = $step['old']['children'][0]['children'] ?? null;
        $newText = $step['next']['children'][0]['children'] ?? null;

        return $oldText !== null && $newText !== null
            ? DiffMarkup::withInside($right, $this->inlineSteps($oldText, $newText))
            : DiffMarkup::withInside($left, DiffMarkup::mark('old', DiffMarkup::inside($left)));
    }

    /**
     * definitionDiff diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param string $html
     */
    private function definitionDiff(array $old, array $next, string $html): string
    {
        $items = [];
        foreach (self::align($old['children'] ?? [], $next['children'] ?? []) as $step) {
            $items[] = $this->definitionStep($step, $old, $next);
        }

        return DiffMarkup::withInside(
            $html,
            "\n" . implode("\n", array_map(static fn (string $item): string => DiffMarkup::indent($item, 1), $items)) . "\n",
        );
    }

    /**
     * definitionStep diff rendering step.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     * @phpstan-param Step $step
     *
     * @param array<mixed> $step
     * @param array<mixed> $old
     * @param array<mixed> $next
     */
    private function definitionStep(array $step, array $old, array $next): string
    {
        $a = $step['old'] ?? null;
        $b = $step['next'] ?? null;
        $before = $a === null ? '' : $this->definitionElement($old, $a, true);
        $after = $b === null ? '' : $this->definitionElement($next, $b, false);
        if ($step['kind'] === 'old' || $step['kind'] === 'new') {
            $whole = $step['kind'] === 'old' ? $a : $b;
            $target = $step['kind'] === 'old' ? $before : $after;

            return ($whole['type'] ?? null) === 'definition_description'
                ? $this->items->marked($step['kind'], $whole['children'] ?? [], $target)
                : DiffMarkup::withInside($target, DiffMarkup::mark($step['kind'], DiffMarkup::inside($target)));
        }
        if ($step['kind'] === 'same' && DiffMarkup::inert($before) === DiffMarkup::inert($after)) {
            return $after;
        }
        if ($a === null || $b === null) {
            return $after;
        }

        return $this->pairedDefinition($a, $b, $before, $after);
    }

    /**
     * Compare the text slot of corresponding definition elements.
     *
     * @phpstan-param DiffNode $a
     * @phpstan-param DiffNode $b
     *
     * @param array<mixed> $a
     * @param array<mixed> $b
     * @param string $before
     * @param string $after
     */
    private function pairedDefinition(array $a, array $b, string $before, string $after): string
    {
        $left = $a['type'] === 'definition_term' ? ($a['children'] ?? []) : self::descriptionInlines($a);
        $right = $b['type'] === 'definition_term' ? ($b['children'] ?? []) : self::descriptionInlines($b);
        if ($left !== null && $right !== null && !preg_match('/<p[\s>]/', $after)) {
            return DiffMarkup::withInside($after, $this->inlineSteps($left, $right));
        }
        if ($a['type'] === 'definition_description' && $b['type'] === 'definition_description') {
            return $this->items->paired($a['children'] ?? [], $b['children'] ?? [], $after);
        }

        return DiffMarkup::pairInside($before, $after);
    }

    /**
     * The inline children of a description that holds one paragraph and nothing else.
     *
     * @phpstan-param DiffNode $node
     *
     * @phpstan-return list<DiffNode>|null
     *
     * @param array<mixed> $node
     *
     * @return array<mixed>|null
     */
    private static function descriptionInlines(array $node): ?array
    {
        $children = $node['children'] ?? [];

        return count($children) === 1 && $children[0]['type'] === 'paragraph' ? $children[0]['children'] ?? [] : null;
    }

    /**
     * definitionElement diff rendering step.
     *
     * @phpstan-param DiffNode $child
     * @phpstan-param DiffNode $list
     *
     * @param array<mixed> $list
     * @param array<mixed> $child
     * @param bool $deleted
     */
    private function definitionElement(array $list, array $child, bool $deleted): string
    {
        $list['children'] = [$child];
        $html = $this->fragment($list, $deleted);
        $tag = $child['type'] === 'definition_term' ? 'dt' : 'dd';

        return preg_match('~<' . $tag . '\\b[^>]*>.*?</' . $tag . '>~s', $html, $match) ? DiffMarkup::indent($match[0], -1) : '';
    }

    private function reconcile(string $html, string $canonical): string
    {
        $expected = self::identityValues($canonical);
        $actual = self::identityValues($html);
        $seen = array_fill_keys(self::LIVE_NAMES, 0);

        return self::mapLiveTags($html, static function (string $tag) use ($expected, $actual, &$seen): string {
            return preg_replace_callback(self::LIVE_ATTRIBUTE, static function (array $match) use ($expected, $actual, &$seen): string {
                $name = strtolower($match[2]);
                $index = $seen[$name]++;
                if (count($expected[$name]) !== count($actual[$name])) {
                    return $match[0];
                }
                $quote = str_contains($match[0], '="') ? '"' : (str_contains($match[0], "='") ? "'" : '');

                return $match[1] . $match[2] . '=' . $quote . $expected[$name][$index] . $quote;
            }, $tag) ?? $tag;
        });
    }

    /**
     * @return array<string, list<string>>
     */
    private static function identityValues(string $html): array
    {
        $values = array_fill_keys(self::LIVE_NAMES, []);
        self::mapLiveTags($html, static function (string $tag) use (&$values): string {
            preg_match_all(self::LIVE_ATTRIBUTE, $tag, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            foreach ($matches as $match) {
                $values[strtolower($match[2])][] = $match[3] ?? $match[4] ?? $match[5] ?? '';
            }

            return $tag;
        });

        return $values;
    }

    private static function mapLiveTags(string $html, Closure $visit): string
    {
        $hidden = [];

        return preg_replace_callback(self::HTML_TAG, static function (array $match) use ($visit, &$hidden): string {
            $tag = $match[0];
            if (str_starts_with($tag, '</del')) {
                array_pop($hidden);

                return $tag;
            }
            $inside = $hidden[count($hidden) - 1] ?? false;
            if (str_starts_with($tag, '<del')) {
                $generated = str_contains($tag, 'class="carve-diff"');
                $hidden[] = $inside || $generated;

                return $inside || $generated ? $tag : $visit($tag);
            }

            return $inside ? $tag : $visit($tag);
        }, $html) ?? $html;
    }
}
