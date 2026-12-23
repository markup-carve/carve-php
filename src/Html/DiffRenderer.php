<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Closure;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\ClosureRenderer;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Snippet\Expander;
use UnexpectedValueException;

/**
 * @phpstan-type DiffNode array{
 *     type:string,children?:list<DiffNode>,caption?:DiffNode,value?:string,kind?:string,level?:int,span?:mixed,
 *     task?:array<string, string>,key?:string,name?:string,marker?:array{kind:string,start?:int|null},
 *     pos?:array{startOffset?:int,endOffset?:int,file?:string},diffTaskName?:string,
 * }
 * @phpstan-type Step array{kind:'same'|'pair',old:DiffNode,next:DiffNode}|array{kind:'old',old:DiffNode}|array{kind:'new',next:DiffNode}
 *
 * @internal
 */
final class DiffRenderer
{
    use DiffRendererBlocks;

    private DiffMarkup $markup;

    private DiffTaskLabels $taskLabels;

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

    private DiffFragmentTargets $oldTargets;

    private DiffFragmentTargets $nextTargets;

    /**
     * Hold both render views and the options for this diff call.
     *
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode $old
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Node $oldView The view `$old` was read from, whose targets its fragments keep.
     * @param \MarkupCarve\Carve\Node $nextView
     */
    private function __construct(
        private array $old,
        private array $next,
        private array $options,
        Node $oldView,
        Node $nextView,
    ) {
        $this->oldTargets = new DiffFragmentTargets($oldView);
        $this->nextTargets = new DiffFragmentTargets($nextView);
        $this->markup = new DiffMarkup();
        $this->taskLabels = new DiffTaskLabels();
        $this->oldDefinitions = new DiffDefinitions($old);
        $this->nextDefinitions = new DiffDefinitions($next);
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
        $old = self::readView($before, $options, $oldView);
        $next = self::readView($after, $options, $nextView);
        if (($options['profile'] ?? RenderProfile::Full->value) !== RenderProfile::Full->value) {
            $opts = EngineOptions::from($options, ['parse', 'resolve', 'render']);
            $old = (new DiffProfileView($opts))->of($oldView);
            $next = (new DiffProfileView($opts))->of($nextView);
        }
        if (self::equal($old, $next)) {
            return Engine::render($after, $options);
        }
        $diff = new self($old, $next, $options, $oldView, $nextView);
        $html = $diff->documentSteps($old['children'] ?? [], $next['children'] ?? []);
        $notes = $diff->diffNotes();
        if ($notes !== '') {
            $html .= ($html === '' ? '' : "\n") . $notes;
        }

        return $diff->reconcile($html, Engine::render($after, $options));
    }

    /**
     * Read the resolved view and validate the recursive slots consumed by the diff.
     *
     * @param-out \MarkupCarve\Carve\Node $view
     *
     * @phpstan-return DiffNode
     *
     * @param \MarkupCarve\Carve\Node $source
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Node|null $view Set to the view itself, without its origins.
     *
     * @return array<mixed>
     */
    private static function readView(Node $source, array $options, ?Node &$view = null): array
    {
        $view = Engine::renderView($source, $options);
        // The render view's `origin` is not an interchange field, and HTML never reads it.
        $pending = [$view];
        while ($pending !== []) {
            $node = array_pop($pending);
            unset($node->f['origin']);
            Expander::eachList($node, static function (iterable $nodes) use (&$pending): void {
                foreach ($nodes as $child) {
                    if ($child instanceof Node) {
                        $pending[] = $child;
                    }
                }
            });
        }
        $value = json_decode(Engine::encodeTree($view), true, 512, JSON_THROW_ON_ERROR);
        self::validateNode($value);

        return $value;
    }

    /**
     * Validate the tree shape before using it as a recursive diff node.
     *
     * @phpstan-assert DiffNode $value
     *
     * @throws \UnexpectedValueException
     */
    public static function validateNode(mixed $value): void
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
     * @param bool $metadata
     */
    private static function normalized(mixed $value, bool $children = true, bool $text = true, bool $metadata = true): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $part) {
            if ($key === 'diffTaskName' || ($metadata && in_array($key, ['pos', 'segments', 'srcByteLength', 'generatedId'], true))) {
                continue;
            }
            if (!$children && in_array($key, ['children', 'fallback', 'title', 'short', 'prefix', 'suffix'], true)) {
                continue;
            }
            if (!$text && $key === 'value' && ($value['type'] ?? null) === 'text') {
                continue;
            }
            $out[$key] = self::normalized($part, $children, $text, $metadata);
        }

        return $out;
    }

    /**
     * C2-A-161: result fields, such as a reference link's destination, make no change.
     */
    private static function equal(mixed $a, mixed $b): bool
    {
        return TreeEquality::normalize(self::normalized($a, metadata: false))
        === TreeEquality::normalize(self::normalized($b, metadata: false));
    }

    private static function compatible(mixed $a, mixed $b): bool
    {
        if (!is_array($a) || !is_array($b)) {
            return false;
        }

        return ($a['type'] ?? null) === ($b['type'] ?? null)
            && TreeEquality::normalize(self::normalized($a, false, false))
        === TreeEquality::normalize(self::normalized($b, false, false));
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
                $value = TreeEquality::normalize(self::normalized($item, metadata: false));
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
     * @template T
     *
     * @param list<T> $a
     * @param list<T> $b
     * @param bool $nodes
     *
     * @return list<array{kind: 'same'|'pair', old: T, next: T}|array{kind: 'old', old: T}|array{kind: 'new', next: T}>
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
     * @template T
     *
     * @param list<T> $a
     * @param list<T> $b
     * @param bool $nodes
     *
     * @return list<array{kind: 'same'|'pair', old: T, next: T}|array{kind: 'old', old: T}|array{kind: 'new', next: T}>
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
     * @param bool $inner A block inside a quote, item or description: a heading there has no section wrapper.
     * @param bool $taskNames Keep the authored task names of an aligned list item.
     */
    private function fragment(
        array $node,
        bool $deleted = false,
        bool $oldLive = false,
        bool $inner = false,
        bool $taskNames = false,
    ): string {
        $doc = $deleted || $oldLive ? $this->old : $this->next;
        $definitions = $deleted || $oldLive ? $this->oldDefinitions : $this->nextDefinitions;
        $doc['children'] = [$node, ...$definitions->for($node)];
        $options = $deleted ? $this->oldOptions() : $this->options;
        if ($inner) {
            $options['sections'] = false;
        }
        $targets = $deleted || $oldLive ? $this->oldTargets : $this->nextTargets;
        $wire = ($this->options['profile'] ?? RenderProfile::Full->value) === RenderProfile::Full->value
            ? $doc : DiffTaskLabels::strip($doc);
        $html = $this->markup->withoutNotes(Engine::render($wire, $options, fragment: $targets));
        if ($taskNames || ($this->options['profile'] ?? RenderProfile::Full->value) !== RenderProfile::Full->value) {
            $html = $this->taskLabels->restore($html, $node);
        }

        return $deleted ? $this->markup->inert($html) : $html;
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
            $options['codeBlockRenderer'] = static fn (CodeBlock $node, string $default): mixed => self::escapeHost(
                $callback($node, $default),
            );
        }
        $renderers = $options['renderers'] ?? [];
        if (is_array($renderers)) {
            foreach ($renderers as $name => $renderer) {
                $inner = $renderer instanceof Closure ? new ClosureRenderer($renderer) : $renderer;
                if ($inner instanceof NodeRenderer) {
                    $renderers[$name] = new OldOnlyRenderer($inner);
                }
            }
            $options['renderers'] = $renderers;
        }

        return $options;
    }

    private static function escapeHost(mixed $value): mixed
    {
        return is_string($value) ? self::escapeHtml($value) : $value;
    }

    private static function escapeHtml(string $value): string
    {
        return str_replace("\u{00A0}", '&nbsp;', htmlspecialchars($value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'));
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
        if ($node['type'] === 'text' && ($this->options['profile'] ?? RenderProfile::Full->value) === RenderProfile::Full->value) {
            return Escape::text($node['value'] ?? '');
        }

        return $this->markup->inside($this->fragment(['type' => 'paragraph', 'children' => [$node]], $deleted, $oldLive));
    }

    /**
     * Split text into maximal Unicode class runs.
     *
     * @param string $text
     *
     * @return list<string>
     */
    private function tokens(string $text): array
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
        // A disjoint word has no text token to align with the new value.
        if ($old !== '' && preg_match('/^[\p{L}\p{N}\p{M}]+$/uD', $old) === 1 && !str_contains($next, $old)) {
            return $this->markup->mark('old', $this->inlineFragment(['type' => 'text', 'value' => $old], true))
                . $this->markup->mark('new', $this->inlineFragment(['type' => 'text', 'value' => $next]));
        }
        $out = '';
        $removed = '';
        $added = '';
        foreach (self::align($this->tokens($old), $this->tokens($next), false) as $step) {
            if ($step['kind'] === 'same') {
                $out .= $this->markup->mark('old', $removed) . $this->markup->mark('new', $added);
                $removed = $added = '';
                $out .= $this->inlineFragment(['type' => 'text', 'value' => $step['next']]);
            } elseif ($step['kind'] === 'old') {
                $removed .= $this->inlineFragment(['type' => 'text', 'value' => $step['old']], true);
            } else {
                $added .= $this->inlineFragment(['type' => 'text', 'value' => $step['next']]);
            }
        }

        return $out . $this->markup->mark('old', $removed) . $this->markup->mark('new', $added);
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
        $slots = ['children' => true];
        if (isset($a['children'], $b['children']) && self::equal(array_diff_key($a, $slots), array_diff_key($b, $slots))) {
            return $this->markup->withInside($this->inlineFragment($b), $this->inlineSteps($a['children'], $b['children']));
        }

        return $this->markup->mark('old', $this->inlineFragment($a, true))
            . $this->markup->mark('new', $this->inlineFragment($b));
    }

    /**
     * inlineSteps diff rendering step.
     *
     * @param list<DiffNode> $a
     * @param list<DiffNode> $b
     */
    private function inlineSteps(array $a, array $b): string
    {
        $out = '';
        foreach (self::align($a, $b) as $step) {
            $kind = $step['kind'];
            if ($kind === 'old' && isset($step['old'])) {
                $out .= $this->markup->mark('old', $this->inlineFragment($step['old'], true));
            } elseif ($kind === 'new' && isset($step['next'])) {
                $out .= $this->markup->mark('new', $this->inlineFragment($step['next']));
            } elseif ($kind === 'pair' && isset($step['old'], $step['next'])) {
                $out .= $this->pairedInline($step['old'], $step['next']);
            } elseif (isset($step['old'], $step['next'])) {
                $after = $this->inlineFragment($step['next']);
                $live = $this->inlineFragment($step['old'], false, true);
                $out .= $this->markup->inert($live) === $this->markup->inert($after) ? $after
                    : $this->markup->mark('old', $this->inlineFragment($step['old'], true)) . $this->markup->mark('new', $after);
            }
        }

        return $out;
    }

    /**
     * blockSteps diff rendering step.
     *
     * @param list<DiffNode> $a
     * @param list<DiffNode> $b
     */
    private function blockSteps(array $a, array $b): string
    {
        $out = [];
        foreach (self::align($a, $b) as $step) {
            $html = $this->blockStep($step, true);
            if ($html !== '') {
                $out[] = $html;
            }
        }

        return implode("\n", $out);
    }

    /**
     * documentSteps diff rendering step.
     *
     * @param list<DiffNode> $a
     * @param list<DiffNode> $b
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
                $out[] = $this->markup->indent($html, count($levels));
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
        $heading = preg_replace('/^  /m', '', $heading) ?? $heading;
        if ($step['kind'] === 'new') {
            $heading = $this->markup->mark('new', $heading, true);
        }
        $out[] = $this->markup->indent($heading, count($levels));

        return true;
    }

    private function diffNotes(): string
    {
        $before = $this->noteSection($this->old);
        $after = $this->noteSection($this->next);

        return $before === $after ? $after : $this->markup->replaced($this->markup->inert($this->noteSection($this->old, true)), $after);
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
        $wire = ($this->options['profile'] ?? RenderProfile::Full->value) === RenderProfile::Full->value
            ? $doc : DiffTaskLabels::strip($doc);
        $html = Engine::render($wire, $deleted ? $this->oldOptions() : $this->options);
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
