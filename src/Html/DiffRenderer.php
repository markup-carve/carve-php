<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Closure;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\ClosureRenderer;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Html\Typed\Diff\DiffStepKind;
use MarkupCarve\Carve\Html\Typed\Diff\LinkNoteMarks;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\RenderProfile;
use UnexpectedValueException;

/**
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 * @phpstan-type DiffNode array{
 *     type:string,children?:list<DiffNode>,caption?:DiffNode,value?:string,kind?:string,level?:int,span?:mixed,
 *     task?:array<string, string>,key?:string,name?:string,marker?:array{kind:string,start?:int|null},
 *     href?:string,fallback?:list<DiffNode>,role?:string,attrs?:Json,pos?:array{startOffset?:int,endOffset?:int,file?:string},diffTaskName?:string,
 *     diffKey?:string,diffFile?:\MarkupCarve\Carve\Html\DiffDefinitions,
 * }
 * @phpstan-type Step array{kind:'same'|'pair',old:DiffNode,next:DiffNode}|array{kind:'old',old:DiffNode}|array{kind:'new',next:DiffNode}
 *
 * @internal
 */
final class DiffRenderer
{
    use DiffRendererBlocks;
    use DiffRendererInlines;
    use DiffRendererNotes;
    use DiffRendererRuns;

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
     * @var \MarkupCarve\Carve\Html\Typed\Diff\LinkNoteMarks|null Set while the text of a changed link renders.
     */
    private ?LinkNoteMarks $linkNotes = null;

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
     * @param \MarkupCarve\Carve\EngineOptions $engineOptions The same options, as the engine reads them.
     */
    private function __construct(
        private array $old,
        private array $next,
        private array $options,
        Node $oldView,
        Node $nextView,
        private EngineOptions $engineOptions,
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
     * @param \MarkupCarve\Carve\EngineOptions|null $opts The same options, as the engine reads them.
     */
    public static function render(Node $before, Node $after, array $options, ?EngineOptions $opts = null): string
    {
        $opts ??= EngineOptions::from($options, ['parse', 'resolve', 'render']);
        $oldView = Engine::diffView($before, clone $opts)->doc;
        $nextRender = Engine::diffView($after, clone $opts);
        $nextView = $nextRender->doc;
        $old = self::readView($oldView);
        $next = self::readView($nextView);
        if (($options['profile'] ?? RenderProfile::Full->value) !== RenderProfile::Full->value) {
            $old = (new DiffProfileView($opts))->of($oldView);
            $next = (new DiffProfileView($opts))->of($nextView);
        }
        if (self::equal($old, $next)) {
            return $nextRender->html(clone $opts);
        }
        $diff = new self($old, $next, $options, $oldView, $nextView, $opts);
        $diff->readNotes();
        $html = $diff->documentSteps();
        $notes = $diff->notesBehind();
        if ($notes !== '') {
            $html .= ($html === '' ? '' : "\n") . $notes;
        }

        return $diff->reconcile((new OpaqueHtml())->show($html), $nextRender->html(clone $opts));
    }

    /**
     * Read the resolved view and validate the recursive slots consumed by the diff.
     *
     * @phpstan-return DiffNode
     *
     * @return array<mixed>
     */
    private static function readView(Node $view): array
    {
        $value = DeepJson::decode(Engine::encodeTree($view), true);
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
        if (array_is_list($value)) {
            $value = self::inPlace($value);
        }
        $out = [];
        foreach ($value as $key => $part) {
            if (in_array($key, ['diffTaskName', DiffDefinitions::FIELD], true)) {
                continue;
            }
            if ($metadata && in_array($key, ['pos', 'segments', 'srcByteLength', 'generatedId'], true)) {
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
     * The items of a list, the blocks of an expanded include in its place (C2-N-075).
     *
     * @param list<mixed> $items
     *
     * @return list<mixed>
     */
    private static function inPlace(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (is_array($item) && is_array($item['children'] ?? null) && DiffDefinitions::expands($item)) {
                array_push($out, ...self::inPlace(array_values($item['children'])));
            } else {
                $out[] = $item;
            }
        }

        return $out;
    }

    /**
     * Calls `$write` while the definitions of each side are those of the file its block stands in.
     *
     * @phpstan-param DiffNode|null $old
     * @phpstan-param DiffNode|null $next
     * @phpstan-param \Closure(): string $write
     *
     * @param array<mixed>|null $old
     * @param array<mixed>|null $next
     * @param \Closure $write
     */
    private function inFiles(?array $old, ?array $next, Closure $write): string
    {
        $around = [$this->oldDefinitions, $this->nextDefinitions];
        $this->oldDefinitions = $old[DiffDefinitions::FIELD] ?? $around[0];
        $this->nextDefinitions = $next[DiffDefinitions::FIELD] ?? $around[1];
        $html = $write();
        [$this->oldDefinitions, $this->nextDefinitions] = $around;

        return $html;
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
        unset($a[DiffInlineKeys::FIELD], $b[DiffInlineKeys::FIELD]);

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
        $keys = new DiffInlineKeys();
        foreach ([$a, $b] as $side => $items) {
            foreach ($items as $item) {
                $key = is_array($item) ? $item[DiffInlineKeys::FIELD] ?? null : null;
                if (!is_string($key)) {
                    $key = $keys->text(TreeEquality::normalize(self::normalized($item, metadata: false)));
                }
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
     * @param bool $places The first `footnotes` directive in it places the notes.
     */
    private function fragment(
        array $node,
        bool $deleted = false,
        bool $oldLive = false,
        bool $inner = false,
        bool $taskNames = false,
        bool $places = false,
    ): string {
        $doc = $deleted || $oldLive ? $this->old : $this->next;
        $definitions = $node[DiffDefinitions::FIELD] ?? ($deleted || $oldLive ? $this->oldDefinitions : $this->nextDefinitions);
        unset($node[DiffDefinitions::FIELD]);
        $doc['children'] = $definitions->around($node);
        $options = $deleted ? $this->oldOptions() : $this->options;
        if ($inner) {
            $options['sections'] = false;
        }
        $targets = $deleted || $oldLive ? $this->oldTargets : $this->nextTargets;
        $wire = ($this->options['profile'] ?? RenderProfile::Full->value) === RenderProfile::Full->value
            ? $doc : DiffTaskLabels::strip($doc);
        $targets->isBlock = true;
        $targets->placesNotes = $places;
        try {
            $html = Engine::render($wire, $options, fragment: $targets);
        } finally {
            $targets->isBlock = false;
        }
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
        return $this->inlineHtml($node, $deleted, $oldLive)->html;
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
     * @param array<string, Json> $a
     * @param array<string, Json> $b
     */
    private function pairedInline(array $a, array $b): string
    {
        if ($a['type'] === 'text') {
            return $this->textDiff($a['value'] ?? '', $b['value'] ?? '');
        }
        // Its body stands in the endnotes; its place writes a note mark alone.
        if ($a['type'] === NodeType::InlineFootnote->value && $b['type'] === $a['type']) {
            return $this->sameInline($a, $b);
        }
        $slots = ['children' => true, DiffInlineKeys::FIELD => true];
        if (!isset($a['children'], $b['children']) || !self::equal(array_diff_key($a, $slots), array_diff_key($b, $slots))) {
            return $this->markedInline(DiffStepKind::Old, $a) . $this->markedInline(DiffStepKind::New, $b);
        }
        $keys = new DiffInlineKeys();
        [$a, $b] = [$keys->with($a), $keys->with($b)];
        if ($b['type'] === NodeType::Link->value) {
            return $this->pairedLink($a, $b);
        }

        return $this->markup->withInside($this->shell($b), $this->inlineSteps($a['children'] ?? [], $b['children'] ?? []));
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
        foreach ($this->alignInlines($a, $b) as $step) {
            $kind = $step['kind'];
            if ($kind === 'old' && isset($step['old'])) {
                $out .= $this->markedInline(DiffStepKind::Old, $step['old']);
            } elseif ($kind === 'new' && isset($step['next'])) {
                $out .= $this->markedInline(DiffStepKind::New, $step['next']);
            } elseif ($kind === 'pair' && isset($step['old'], $step['next'])) {
                $out .= $this->pairedInline($step['old'], $step['next']);
            } elseif (isset($step['old'], $step['next'])) {
                $out .= $this->sameInline($step['old'], $step['next']);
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
        foreach (self::align($this->oldDefinitions->inPlace($a), $this->nextDefinitions->inPlace($b)) as $step) {
            $html = $this->blockStep($step, true);
            if ($html !== '') {
                $out[] = $html;
            }
        }

        return implode("\n", $out);
    }

    /**
     * documentSteps diff rendering step.
     */
    private function documentSteps(): string
    {
        $steps = self::align(
            $this->oldDefinitions->inPlace($this->old['children'] ?? []),
            $this->nextDefinitions->inPlace($this->next['children'] ?? []),
        );
        $templates = $this->runTemplates($steps);
        $out = [];
        $levels = [];
        foreach ($steps as $at => $step) {
            if (($this->options['sections'] ?? true) !== false && $this->appendHeadingStep($step, $levels, $out)) {
                continue;
            }
            $html = $this->documentStep($step, $templates[$at] ?? null);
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

    private function reconcile(string $html, string $canonical): string
    {
        $actual = $this->identityValues($html);
        $values = [];
        foreach ($this->identityValues($canonical) as $name => $expected) {
            $values[$name] = (new LiveValues($expected))->over($actual[$name]);
        }
        $seen = array_fill_keys(self::LIVE_NAMES, 0);

        return $this->mapLiveTags($html, static function (string $tag) use ($values, &$seen): string {
            return preg_replace_callback(self::LIVE_ATTRIBUTE, static function (array $match) use ($values, &$seen): string {
                $name = strtolower($match[2]);
                $index = $seen[$name]++;
                $quote = str_contains($match[0], '="') ? '"' : (str_contains($match[0], "='") ? "'" : '');

                return $match[1] . $match[2] . '=' . $quote . $values[$name][$index] . $quote;
            }, $tag) ?? $tag;
        });
    }

    /**
     * @return array<string, list<string>>
     */
    private function identityValues(string $html): array
    {
        $values = array_fill_keys(self::LIVE_NAMES, []);
        $this->mapLiveTags($html, static function (string $tag) use (&$values): string {
            preg_match_all(self::LIVE_ATTRIBUTE, $tag, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            foreach ($matches as $match) {
                $values[strtolower($match[2])][] = $match[3] ?? $match[4] ?? $match[5] ?? '';
            }

            return $tag;
        });

        return $values;
    }

    private function mapLiveTags(string $html, Closure $visit): string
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
