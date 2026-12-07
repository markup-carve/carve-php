<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Lint\Snippets;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\Slug;
use MarkupCarve\Carve\Snippet\Expander;

/**
 * Internal engine type.
 *
 * @internal
 */
final class HeadingIdFix
{
    /**
     * @param string $source
     * @param array<string, mixed>|null $settings
     *
     * @return array<int, list<array{int, int, string}>>
     */
    public static function plans(string $source, ?array $settings): array
    {
        $requestedMode = $settings['headingIds'] ?? null;
        $mode = Options::from(['headingIds' => is_string($requestedMode) ? $requestedMode : HeadingIds::KeepCase->value])->headingIds;
        if ($mode === HeadingIds::Off) {
            return [];
        }
        $parseOptions = ['headingIds' => $mode->value] + array_intersect_key($settings ?? [], ['extensions' => true]);
        $authored = Engine::parseWithLayout($source, $parseOptions)->tree;
        $all = self::nodes($authored);
        // The headings of an included file take ids too, and this pass does not read them.
        foreach ($all as $node) {
            if ($node->type === 'include' || self::hidesFragment($node)) {
                return [];
            }
        }
        $rendered = Extensions::copy($authored);
        Expander::expand($rendered, false);
        Resolver::resolve($rendered, $source, Options::from(['headingIds' => $mode->value]));
        [$generated, $taken, $stems] = self::idFacts(self::nodes($rendered));
        [$refs, $raw] = self::referenceFacts($all);
        if ($settings === null && array_diff(array_keys($refs), array_keys($taken)) !== []) {
            return [];
        }
        $plans = [];
        foreach ($all as $node) {
            $plan = self::headingPlan($source, $node, $mode, $generated, $taken, $stems, $refs, $raw);
            if ($plan !== null) {
                $plans[$plan[0]] = $plan[1];
            }
        }

        return $plans;
    }

    private static function hidesFragment(Node $node): bool
    {
        $value = $node->f['value'] ?? null;

        return ($node->type === 'raw_block' || $node->type === 'raw_inline') && is_string($value)
            && preg_match('/=\s*["\']?\s*&|#[^\s"\'<>]*&/', $value) === 1;
    }

    /**
     * @param list<\MarkupCarve\Carve\Node> $nodes
     *
     * @return array{array<int, string>, array<string, true>, array<string, true>}
     */
    private static function idFacts(array $nodes): array
    {
        $generated = [];
        $taken = [];
        $stems = [];
        foreach ($nodes as $node) {
            $attrs = $node->attrs();
            $id = $attrs instanceof Attrs ? $attrs->id : null;
            if (is_string($id)) {
                $taken[$id] = true;
            }
            if ($node->type === 'raw_block' || $node->type === 'raw_inline') {
                $value = $node->f['value'] ?? null;
                preg_match_all('/(?<![\w-])id\s*=\s*["\']?([^\s"\'<>]+)/i', is_string($value) ? $value : '', $matches);
                $taken += array_fill_keys($matches[1], true);
            }
            $id = $node->f['generatedId'] ?? null;
            if ($node->type !== 'heading' || !is_string($id)) {
                continue;
            }
            $generated[$node->start] = $id;
            $taken[$id] = true;
            $base = self::stem($id);
            if ($base !== null) {
                $stems[$base] = true;
            }
        }

        return [$generated, $taken, $stems];
    }

    /**
     * @param list<\MarkupCarve\Carve\Node> $nodes
     *
     * @return array{array<string, list<\MarkupCarve\Carve\Node>>, array<string, true>}
     */
    private static function referenceFacts(array $nodes): array
    {
        $refs = [];
        $raw = [];
        foreach ($nodes as $node) {
            $id = self::referenceId($node);
            if ($id !== null) {
                $refs[$id][] = $node;
            }
            if ($node->type === 'raw_block' || $node->type === 'raw_inline') {
                $value = $node->f['value'] ?? null;
                preg_match_all('~[^\s"\'`<>=#()[\]{},;:&./?!\\\\]+~', is_string($value) ? $value : '', $matches);
                foreach ($matches[0] as $word) {
                    $raw[self::decoded($word)] = true;
                }
            }
        }

        return [$refs, $raw];
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Node $node
     * @param \MarkupCarve\Carve\Generated\Option\HeadingIds $mode
     * @param array<int, string> $generated
     * @param array<string, true> $taken
     * @param array<string, true> $stems
     * @param array<string, list<\MarkupCarve\Carve\Node>> $refs
     * @param array<string, true> $raw
     *
     * @return array{int, list<array{int, int, string}>}|null
     */
    private static function headingPlan(
        string $source,
        Node $node,
        HeadingIds $mode,
        array $generated,
        array &$taken,
        array $stems,
        array $refs,
        array $raw,
    ): ?array {
        if ($node->type !== 'heading' || Snippets::hasId($node)) {
            return null;
        }
        $use = Snippets::firstHeadingSnippetUse($node);
        $old = $generated[$node->start] ?? null;
        if ($use === null || $old === null || isset($raw[$old])) {
            return null;
        }
        $plain = trim(PlainText::of($node->children ?? []));
        $base = self::stem($old);
        if (preg_match('/[\p{L}\p{N}]/u', $plain) !== 1 || isset($stems[$old]) || $base !== null && isset($taken[$base])) {
            return null;
        }
        $id = Slug::of($plain, $mode);
        $block = self::idBlock($id);
        if ($block === null || isset($taken[$id]) && $id !== $old) {
            return null;
        }
        $line = self::insertion($source, $node, $block);
        if ($line === null) {
            return null;
        }
        $edits = [$line];
        foreach ($refs[$old] ?? [] as $ref) {
            if ($ref->type === 'link' && isset($ref->f['refForm'])) {
                continue;
            }
            $edit = self::referenceEdit($source, $ref, $old, $id);
            if ($edit === null) {
                return null;
            }
            $edits[] = $edit;
        }
        $taken[$id] = true;

        return [$use->start, $edits];
    }

    /**
     * @return list<\MarkupCarve\Carve\Node>
     */
    private static function nodes(Node $root): array
    {
        $found = [];
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            $found[] = $node;
            Expander::eachList($node, static function (array &$children) use (&$pending): void {
                for ($i = count($children) - 1; $i >= 0; $i--) {
                    $pending[] = $children[$i];
                }
            });
        }

        return $found;
    }

    private static function stem(string $id): ?string
    {
        return preg_match('/^(.+)-\d+$/', $id, $match) === 1 ? $match[1] : null;
    }

    private static function decoded(string $fragment): string
    {
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $fragment) === 1) {
            return $fragment;
        }
        $decoded = rawurldecode($fragment);

        return mb_check_encoding($decoded, 'UTF-8') ? $decoded : $fragment;
    }

    private static function referenceId(Node $node): ?string
    {
        if ($node->type === 'xref') {
            $key = $node->f['key'] ?? null;

            return ($node->f['namespace'] ?? null) === 'heading' && is_string($key) ? $key : null;
        }
        if ($node->type !== 'link' && $node->type !== 'link_reference_definition') {
            return null;
        }
        $href = $node->f['href'] ?? null;

        return is_string($href) && str_starts_with($href, '#') ? self::decoded(explode(':~:', substr($href, 1))[0]) : null;
    }

    private static function idBlock(string $id): ?string
    {
        foreach (['{#' . $id . '}', '{id="' . $id . '"}'] as $block) {
            if (AttributeParser::read($block, 0, strlen($block), new Attrs()) === strlen($block)) {
                return $block;
            }
        }

        return null;
    }

    /**
     * @return array{int, int, string}|null
     */
    private static function insertion(string $source, Node $heading, string $block): ?array
    {
        $first = null;
        foreach ($heading->children ?? [] as $child) {
            if ($child->start >= 0) {
                $first = $child->start;

                break;
            }
        }
        if ($first === null) {
            return null;
        }
        $lineStart = $first === 0 ? false : strrpos($source, "\n", $first - strlen($source) - 1);
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $before = substr($source, $lineStart, $first - $lineStart);
        if (preg_match('/(?:={1,6}|#{1,6})[ \t]+$/', $before, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $lead = substr($before, 0, $match[0][1]);
        $at = $lineStart + strlen($lead);
        $eol = $lineStart >= 2 && $source[$lineStart - 2] === "\r" ? "\r\n" : "\n";

        return [$at, $at, $block . $eol . preg_replace('/[^>\s]/', ' ', $lead)];
    }

    /**
     * The literal fragment at the destination of a reference definition, after its label.
     */
    private static function definitionFragment(string $part, string $old): int|false
    {
        if (preg_match('/\]:[ \t]*<?/', $part, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }
        $index = $match[0][1] + strlen($match[0][0]);
        $next = $part[$index + strlen($old)] ?? '';

        return str_starts_with(substr($part, $index), $old) && in_array($next, ['', ' ', "\t", "\n", "\r", '>'], true)
            ? $index
            : false;
    }

    /**
     * @return array{int, int, string}|null
     */
    private static function referenceEdit(string $source, Node $node, string $oldId, string $id): ?array
    {
        if ($node->start < 0) {
            return null;
        }
        $old = '#' . $oldId;
        $part = substr($source, $node->start, $node->end - $node->start);
        $needle = match ($node->type) {
            'xref' => '</' . $old . '>',
            'link' => '](' . $old,
            default => $old,
        };
        $index = $node->type === 'link_reference_definition' ? self::definitionFragment($part, $old) : strpos($part, $needle);
        if ($index === false || strpos($part, $needle, $index + strlen($needle)) !== false) {
            return null;
        }
        if ($node->type === 'link' && !in_array($part[$index + strlen($needle)] ?? '', [')', ' ', "\t"], true)) {
            return null;
        }
        $at = $node->start + $index + ($node->type === 'link_reference_definition' ? 0 : 2);

        return [$at, $at + strlen($old), '#' . $id];
    }
}
