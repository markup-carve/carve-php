<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Closure;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Engine;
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
 *     pos?:array{startOffset?:int,endOffset?:int,file?:string},
 * }
 * @phpstan-type Step array{kind:'same'|'pair',old:DiffNode,next:DiffNode}|array{kind:'old',old:DiffNode}|array{kind:'new',next:DiffNode}
 *
 * @internal
 */
final class DiffRenderer
{
    private DiffMarkup $markup;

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

    private ?DiffTaskLabels $oldTaskLabels = null;

    private ?DiffTaskLabels $nextTaskLabels = null;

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
        if (($options['profile'] ?? RenderProfile::Full->value) !== RenderProfile::Full->value) {
            $this->oldTaskLabels = new DiffTaskLabels($oldView, $options);
            $this->nextTaskLabels = new DiffTaskLabels($nextView, $options);
        }
        $this->markup = new DiffMarkup();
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
            $old = DiffProfileView::of($oldView, $options);
            $next = DiffProfileView::of($nextView, $options);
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

    /**
     * C2-A-161: result fields, such as a reference link's destination, make no change.
     */
    private static function equal(mixed $a, mixed $b): bool
    {
        return TreeEquality::normalize($a) === TreeEquality::normalize($b);
    }

    private static function compatible(mixed $a, mixed $b): bool
    {
        if (!is_array($a) || !is_array($b)) {
            return false;
        }

        return ($a['type'] ?? null) === ($b['type'] ?? null)
            && TreeEquality::normalize(self::normalized($a, false, false)) === TreeEquality::normalize(self::normalized($b, false, false));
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
                $value = TreeEquality::normalize($item);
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
        $html = $this->markup->withoutNotes(Engine::render($doc, $options, fragment: $targets));
        $labels = $deleted || $oldLive ? $this->oldTaskLabels : $this->nextTaskLabels;
        if ($taskNames) {
            $html = $labels?->restore($html, $node) ?? $html;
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
        if (isset($a['children'], $b['children'])) {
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
        $html = Engine::render($doc, $deleted ? $this->oldOptions() : $this->options);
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

    /**
     * blockStep diff rendering step.
     *
     * @phpstan-param Step $step
     *
     * @param array<mixed> $step
     * @param bool $inner
     */
    private function blockStep(array $step, bool $inner = false): string
    {
        if ($step['kind'] === 'old') {
            return $this->markup->mark('old', $this->fragment(
                $step['old'],
                true,
                inner: $inner,
                taskNames: !$inner && $step['old']['type'] === 'list',
            ), true);
        }
        if ($step['kind'] === 'new') {
            return $this->markup->mark('new', $this->fragment(
                $step['next'],
                inner: $inner,
                taskNames: !$inner && $step['next']['type'] === 'list',
            ), true);
        }
        $old = $step['old'];
        $next = $step['next'];
        $before = $this->fragment($old, true, inner: $inner, taskNames: !$inner && $old['type'] === 'list');
        $after = $this->fragment($next, inner: $inner, taskNames: !$inner && $next['type'] === 'list');
        if ($step['kind'] === 'same' && $this->markup->inert($before) === $this->markup->inert($after)) {
            return $after;
        }
        if ($step['kind'] === 'same' && $this->markup->inert($this->fragment($old, false, true, $inner)) === $this->markup->inert($after)) {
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
                return self::equal($old['children'], $next['children'])
                    ? $this->captionDiff($after, $old, $next) : $this->markup->replaced($before, $after);
            }

            $body = $this->markup->replaceText($after, $this->inlineSteps($old['children'], $next['children']));

            return $this->captionDiff($body, $old, $next);
        }
        if ($next['type'] === 'block_quote') {
            return $this->captionDiff($this->quoteDiff($old, $next, $after), $old, $next);
        }
        if ($next['type'] === 'list') {
            return $this->listDiff($old, $next, $after);
        }
        if ($next['type'] === 'table') {
            return $this->captionDiff($this->tableDiff($old, $next, $after), $old, $next);
        }
        if ($next['type'] === 'definition_list') {
            return $this->definitionDiff($old, $next, $after);
        }

        return $this->markup->replaced($before, $after);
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
            && preg_match('/^<blockquote\b[^>]*><p\b/', $html) === 1
        ) {
            return $this->markup->replaceText($html, $this->inlineSteps($a[0]['children'] ?? [], $b[0]['children'] ?? []));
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
        $inner = $body === '' ? "\n" : "\n" . $this->markup->indent($body, $level + 1) . "\n" . str_repeat('  ', $level);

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
        $html = $this->fragment($list, $deleted, $oldLive, taskNames: true);
        $start = strpos($html, '<li');
        $end = strrpos($html, '</li>');

        return $start === false || $end === false ? '' : $this->markup->indent(substr($html, $start, $end + 5 - $start), -1);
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
        $ordered = ($next['marker']['kind'] ?? '') === 'ordered';
        $ordinal = $next['marker']['start'] ?? 1;
        $removed = false;
        foreach (self::align($old['children'] ?? [], $next['children'] ?? []) as $step) {
            $item = $this->listItemStep($step, $old, $next);
            $removed = $removed || !isset($step['next']);
            $out[] = $ordered && $removed && isset($step['next']) ? $this->markup->liveOrdinal($item, $ordinal) : $item;
            $ordinal += isset($step['next']) ? 1 : 0;
        }
        $first = strpos($html, '<li');
        $end = strrpos($html, '</li>');
        if ($first === false || $end === false) {
            return $html;
        }
        $head = strrpos(substr($html, 0, $first), "\n");
        $head = $head === false ? $first : $head + 1;

        return substr($html, 0, $head) . implode("\n", array_map(fn (string $item): string => $this->markup->indent($item, 1), $out))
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
        $kind = $step['kind'];
        $before = isset($step['old']) ? $this->itemHtml($old, $step['old'], true) : '';
        $after = isset($step['next']) ? $this->itemHtml($next, $step['next'], false) : '';
        if ($kind === 'old' || $kind === 'new') {
            $target = $kind === 'old' ? $before : $after;

            return (new DiffWholeItem($this->markup))->mark(
                $kind,
                ($step[$kind === 'old' ? 'old' : 'next']['children'] ?? []),
                $target,
                $this->fragment(...),
            );
        }
        $live = $step['kind'] === 'same' ? $this->itemHtml($old, $step['old'], false, true) : null;
        if ($live !== null && $this->markup->inert($live) === $this->markup->inert($after)) {
            return $after;
        }

        return $this->pairedListItem($step, $after);
    }

    /**
     * @phpstan-param Step $step
     *
     * @param array<mixed> $step
     * @param string $after
     */
    private function pairedListItem(array $step, string $after): string
    {
        $left = $step['old']['children'] ?? [];
        $right = $step['next']['children'] ?? [];
        $task = isset($step['next']['task']);
        if (count($left) === 1 && count($right) === 1) {
            $a = $left[0];
            $b = $right[0];
            if ($a['type'] === 'paragraph' && $b['type'] === 'paragraph') {
                return $this->markup->replaceItemText(
                    $after,
                    $this->inlineSteps($a['children'] ?? [], $b['children'] ?? []),
                    $task,
                );
            }
        }

        return $this->nestedItem($left, $right, $after, $task);
    }

    /**
     * C2-H-220: a paired item with more than one block aligns its blocks, in the after item's `li`.
     *
     * @param list<DiffNode> $a
     * @param list<DiffNode> $b
     * @param string $after
     * @param bool $task
     */
    private function nestedItem(array $a, array $b, string $after, bool $task): string
    {
        if (!preg_match('/^<(li|dd)\b[^>]*>/', $after, $open)) {
            return $after;
        }
        $lead = substr($after, strlen($open[0]));
        $control = $task && preg_match('/^<input\b[^>]*>/', $lead, $input) ? $input[0] : '';
        $lead = ltrim(substr($lead, strlen($control)), ' ');
        $steps = self::align($a, $b);
        $onLine = ($b[0]['type'] ?? null) === 'paragraph' && $lead !== '' && !str_starts_with($lead, "\n");
        [$first, $rest] = $onLine ? $this->liftedLead($steps, $b[0], preg_match('/^<p[\s>]/', $lead) === 1)
            : ['', $this->itemBlocks($steps)];
        if ($control !== '') {
            if ($first !== '' || !preg_match('/^<p[\s>]/', $rest)) {
                $first = $control . ' ' . $first;
            } elseif (preg_match('/^<p\b[^>]*>/', $rest, $tag)) {
                $rest = $tag[0] . $control . ' ' . substr($rest, strlen($tag[0]));
            }
        }

        return $open[0] . $first . ($rest === '' ? '' : "\n" . $this->markup->indent($rest, 1) . "\n")
            . '</' . $open[1] . '>';
    }

    /**
     * @phpstan-param list<Step> $steps
     * @phpstan-param DiffNode $head
     *
     * @param array<mixed> $steps
     * @param array<mixed> $head
     * @param bool $element
     *
     * @return array{string, string}
     */
    private function liftedLead(array $steps, array $head, bool $element): array
    {
        foreach ($steps as $index => $step) {
            if (($step['next'] ?? null) !== $head) {
                continue;
            }
            if (($step['old']['type'] ?? null) === 'paragraph') {
                $html = $this->blockStep($step, true);
                if (preg_match('~^(<p\b[^>]*>)(.*?)</p>~s', $html, $parts)) {
                    return [$element ? $parts[1] . $parts[2] . '</p>' : $parts[2], $this->itemBlocks($steps, $index)];
                }
            }
            $html = $this->fragment($head, inner: true);
            if (!preg_match('~^(<p\b[^>]*>)(.*?)</p>~s', $html, $parts)) {
                break;
            }
            $old = isset($step['old']) ? $this->markup->mark('old', $this->fragment($step['old'], true, inner: true), true) : '';
            $first = $this->markup->mark('new', $parts[2]);

            return [$element ? $parts[1] . $first . '</p>' : $first, $this->itemBlocks($steps, $index, $old)];
        }

        return ['', $this->itemBlocks($steps)];
    }

    /**
     * @phpstan-param list<Step> $steps
     *
     * @param array<mixed> $steps
     * @param int|null $skip
     * @param string $kept
     */
    private function itemBlocks(array $steps, ?int $skip = null, string $kept = ''): string
    {
        $out = [];
        foreach ($steps as $index => $step) {
            $html = $index === $skip ? $kept : $this->blockStep($step, true);
            if ($html !== '') {
                $out[] = $html;
            }
        }

        return implode("\n", $out);
    }

    /**
     * rowHtml diff rendering step.
     *
     * @phpstan-param DiffNode $table
     *
     * @param array<mixed> $table
     * @param string $type
     * @param bool $deleted
     * @param bool $oldLive
     *
     * @return list<string>
     */
    private function tableRows(array $table, string $type, bool $deleted, bool $oldLive = false): array
    {
        $html = $this->fragment($table, $deleted, $oldLive);
        $tag = match ($type) {
            'table_head' => 'thead', 'table_foot' => 'tfoot', default => 'tbody',
        };
        $sectionStart = strpos($html, '<' . $tag);
        if ($sectionStart === false) {
            return [];
        }
        $openingEnd = strpos($html, '>', $sectionStart);
        $sectionEnd = $openingEnd === false ? false : strpos($html, '</' . $tag . '>', $openingEnd);
        if ($openingEnd === false || $sectionEnd === false) {
            return [];
        }
        $rows = [];
        $at = $openingEnd + 1;
        while (($start = strpos($html, '<tr', $at)) !== false && $start < $sectionEnd) {
            $end = strpos($html, '</tr>', $start);
            if ($end === false || $end > $sectionEnd) {
                break;
            }
            $rows[] = substr($html, $start, $end + 5 - $start);
            $at = $end + 5;
        }

        return $rows;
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
            $rows = $this->alignedTableRows($old, $next, $a, $b, $type);
            $replacement = '<' . $tag . ">\n" . implode("\n", array_map(
                fn (string $row): string => $this->markup->indent($row, 2),
                $rows,
            )) . "\n  </" . $tag . '>';
            $html = $b !== null ? $this->markup->replaceFirst('~<' . $tag . '\\b[^>]*>.*?</' . $tag . '>~s', $html, $replacement)
                : $this->insertTableGroup($html, $type, $replacement);
        }

        return $html;
    }

    /**
     * @phpstan-param DiffNode $old
     * @phpstan-param DiffNode $next
     * @phpstan-param DiffNode|null $a
     * @phpstan-param DiffNode|null $b
     *
     * @param array<mixed> $old
     * @param array<mixed> $next
     * @param array<mixed>|null $a
     * @param array<mixed>|null $b
     * @param string $type
     *
     * @return list<string>
     */
    private function alignedTableRows(array $old, array $next, ?array $a, ?array $b, string $type): array
    {
        $oldRows = $a === null ? [] : $this->tableRows($old, $type, true);
        $liveOldRows = $a === null ? [] : $this->tableRows($old, $type, false, true);
        $nextRows = $b === null ? [] : $this->tableRows($next, $type, false);
        $rows = [];
        $oldIndex = 0;
        $nextIndex = 0;
        foreach (self::align($a['children'] ?? [], $b['children'] ?? []) as $step) {
            if (($step['old']['type'] ?? null) !== 'table_row' && ($step['next']['type'] ?? null) !== 'table_row') {
                continue;
            }
            $rows[] = $this->rowStep($step, $oldRows, $liveOldRows, $nextRows, $oldIndex, $nextIndex);
            $oldIndex += ($step['old']['type'] ?? null) === 'table_row' ? 1 : 0;
            $nextIndex += ($step['next']['type'] ?? null) === 'table_row' ? 1 : 0;
        }

        return $rows;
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
     * @phpstan-param Step $step
     *
     * @param array<mixed> $step
     * @param list<string> $oldRows
     * @param list<string> $liveOldRows
     * @param list<string> $nextRows
     * @param int $oldIndex
     * @param int $nextIndex
     */
    private function rowStep(array $step, array $oldRows, array $liveOldRows, array $nextRows, int $oldIndex, int $nextIndex): string
    {
        $before = ($step['old']['type'] ?? null) === 'table_row' ? ($oldRows[$oldIndex] ?? '') : '';
        $after = ($step['next']['type'] ?? null) === 'table_row' ? ($nextRows[$nextIndex] ?? '') : '';
        if (
            $step['kind'] === 'same' && ($this->markup->inert($before) === $this->markup->inert($after)
            || $this->markup->inert($liveOldRows[$oldIndex] ?? '') === $this->markup->inert($after))
        ) {
            return $after;
        }
        if (isset($step['old'], $step['next'])) {
            return $this->pairedRow($step['old'], $step['next'], $before, $after);
        }
        $kind = $step['kind'];
        $target = $kind === 'old' ? $before : $after;

        return preg_replace_callback(
            '~(<t[dh]\\b[^>]*>)(.*?)(</t[dh]>)~s',
            fn (array $m): string => $m[1] . $this->markup->mark($kind, $m[2]) . $m[3],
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

            return $this->markup->withInside($target, $this->markup->mark($step['kind'], $this->markup->inside($target)));
        }
        if ($step['kind'] === 'same' && $this->markup->inert($left) === $this->markup->inert($right)) {
            return $right;
        }
        $oldText = $step['old']['children'][0]['children'] ?? null;
        $newText = $step['next']['children'][0]['children'] ?? null;

        return $oldText !== null && $newText !== null
            ? $this->markup->withInside($right, $this->inlineSteps($oldText, $newText))
            : $this->markup->withInside($left, $this->markup->mark('old', $this->markup->inside($left)));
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

        return $this->markup->withInside($html, "\n  " . implode("\n  ", $items) . "\n");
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
            $target = $step['kind'] === 'old' ? $before : $after;

            if ($a !== null && $a['type'] === 'definition_term' || $b !== null && $b['type'] === 'definition_term') {
                return $this->markup->withInside($target, $this->markup->mark($step['kind'], $this->markup->inside($target)));
            }

            return $this->descriptionLayout((new DiffWholeItem($this->markup))->mark(
                $step['kind'],
                ($step[$step['kind'] === 'old' ? 'old' : 'next']['children'] ?? []),
                $target,
                $this->fragment(...),
            ));
        }
        if ($step['kind'] === 'same' && $this->markup->inert($before) === $this->markup->inert($after)) {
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
        if ($b['type'] === 'definition_description') {
            return $this->descriptionLayout($this->nestedItem($a['children'] ?? [], $b['children'] ?? [], $after, false));
        }
        $left = $a['type'] === 'definition_term' ? ($a['children'] ?? []) : ($a['children'][0]['children'] ?? null);
        $right = $b['type'] === 'definition_term' ? ($b['children'] ?? []) : ($b['children'][0]['children'] ?? null);

        return $left !== null && $right !== null && !str_contains($after, '<p')
            ? $this->markup->withInside($after, $this->inlineSteps($left, $right))
            : $this->markup->pairInside($before, $after);
    }

    private function descriptionLayout(string $html): string
    {
        $indented = $this->markup->indent($html, 1);

        return str_starts_with($indented, '  ') ? substr($indented, 2) : $indented;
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

        return preg_match('~<' . $tag . '\\b[^>]*>.*?</' . $tag . '>~s', $html, $match) ? $match[0] : '';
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
