<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Options as TypedOptions;

/**
 * Internal engine type.
 *
 * @internal
 */
final class Fixer
{
    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param array<string, int> $counts Applied edits by diagnostic code.
     */
    public static function fix(string $source, array $options, array &$counts = []): string
    {
        $counts = [];
        $fixable = self::catalogFixes();
        $typed = (new CliOptions($options, CliOptions::LINT))->options;
        while (true) {
            $selected = self::nonconflicting(self::edits($source, $options, $typed, $fixable));
            if ($selected === []) {
                break;
            }
            $next = $source;
            foreach (array_reverse($selected) as [$start, $end, $replacement]) {
                $next = substr_replace($next, $replacement, $start, $end - $start);
            }
            if ($next === $source) {
                break;
            }
            foreach ($selected as [, , , $code]) {
                if ($code !== '') {
                    $counts[$code] = ($counts[$code] ?? 0) + 1;
                }
            }
            $source = $next;
        }

        return $source;
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param \MarkupCarve\Carve\Options $typed
     * @param array<string, true> $fixable
     *
     * @return array<array{int, int, string, string}>
     */
    private static function edits(string $source, array $options, TypedOptions $typed, array $fixable): array
    {
        $edits = [];
        $headings = [];
        $specials = new FixSpecials($source, $fixable);
        $fenceFix = null;
        foreach (Carve::lint($source, $typed) as $entry) {
            if ($entry->code->value === 'snippet-in-heading-id' && $entry->file === null && $entry->range !== null) {
                $headings[$entry->range->startOffset] = true;
            }
            if ($entry->code->value === 'fence-title-syntax') {
                if ($fenceFix === null) {
                    $fenceFix = new FenceLineOptionsFix();
                    foreach ((new NodeWalker(Carve::parse($source)))->filter(CodeBlock::class) as $block) {
                        if ($block instanceof CodeBlock && $block->pos !== null) {
                            $fenceFix->addCodeBlock($block->pos->startOffset, $block->pos->endOffset, $block->attrs);
                        }
                    }
                }
                $edit = $fenceFix->edit($source, $entry);
                if ($edit !== null) {
                    $edits[] = $edit;
                }

                continue;
            }
            if ($entry->code->value === 'plus-attach' || $entry->code->value === 'deprecated-semantic-name-form') {
                $edit = $specials->edit($entry);
                if ($edit !== null) {
                    $edits[] = $edit;
                }

                continue;
            }
            $edit = self::regularEdit($source, $entry, $fixable);
            if ($edit !== null) {
                $edits[] = $edit;
            }
        }
        if ($edits !== [] || $headings === []) {
            return $edits;
        }
        // The edits of a heading hold only together, so they wait for a pass without other edits to conflict with.
        foreach (array_intersect_key(HeadingIdFix::plans($source, $options), $headings) as $plan) {
            foreach ($plan as $index => [$start, $end, $text]) {
                $edits[] = [$start, $end, $text, $index === 0 ? 'snippet-in-heading-id' : ''];
            }
        }

        return $edits;
    }

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Diagnostics\Diagnostic $entry
     * @param array<string, true> $fixable
     *
     * @return array{int, int, string, string}|null
     */
    private static function regularEdit(string $source, Diagnostic $entry, array $fixable): ?array
    {
        $range = $entry->range;
        if (!isset($fixable[$entry->code->value]) || $range === null || $entry->file !== null) {
            return null;
        }
        $replacement = self::replacement($source, $entry->code->value, $range);
        if ($replacement === null || $entry->code->value === 'djot-plus-bullet' && !self::opensList($source, $range, $replacement)) {
            return null;
        }
        $start = $range->startOffset;
        $end = $range->endOffset;
        if ($entry->code->value === 'heading-closing-hashes') {
            $sourceLength = strlen($source);
            while ($start > 0 && ($source[$start - 1] === ' ' || $source[$start - 1] === "\t")) {
                $start--;
            }
            while ($end < $sourceLength && ($source[$end] === ' ' || $source[$end] === "\t")) {
                $end++;
            }
        }

        return [$start, $end, $replacement, $entry->code->value];
    }

    private static function opensList(string $source, ByteRange $range, string $replacement): bool
    {
        $changed = substr_replace($source, $replacement, $range->startOffset, $range->endOffset - $range->startOffset);
        $tree = DeepJson::decode(Carve::encodeTree(Carve::parse($changed)), true);

        return is_array($tree) && self::hasItemAt($tree, $range->startOffset);
    }

    /**
     * @param array<mixed> $node
     * @param int $offset
     */
    private static function hasItemAt(array $node, int $offset): bool
    {
        $pos = $node['pos'] ?? null;
        if (($node['type'] ?? null) === 'list_item' && is_array($pos) && ($pos['startOffset'] ?? null) === $offset) {
            return true;
        }
        $children = $node['children'] ?? null;
        foreach (is_array($children) ? $children : [] as $child) {
            if (is_array($child) && self::hasItemAt($child, $offset)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, true>
     */
    private static function catalogFixes(): array
    {
        $catalog = json_decode((string)file_get_contents(dirname(__DIR__, 2) . '/spec/data/lint-rules.json'), true);
        $rows = is_array($catalog) ? ($catalog['rules'] ?? []) : [];
        $fixable = [];
        foreach (is_array($rows) ? $rows : [] as $rule) {
            if (is_array($rule) && isset($rule['fix']) && is_string($rule['id'] ?? null)) {
                $fixable[$rule['id']] = true;
            }
        }
        $fixable['snippet-in-heading-id'] = true;

        return $fixable;
    }

    /**
     * @param array<array{int, int, string, string}> $edits
     *
     * @return array<array{int, int, string, string}>
     */
    private static function nonconflicting(array $edits): array
    {
        usort($edits, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $b[1] <=> $a[1]);
        $selected = [];
        foreach ($edits as $edit) {
            $last = count($selected) - 1;
            if ($last >= 0 && $edit[0] < $selected[$last][1]) {
                if ($edit[0] === $selected[$last][0] && $edit[1] === $selected[$last][1] && $edit[2] !== $selected[$last][2]) {
                    array_pop($selected);
                }

                continue;
            }
            $selected[] = $edit;
        }

        return $selected;
    }

    private static function replacement(string $source, string $code, ByteRange $range): ?string
    {
        $text = substr($source, $range->startOffset, $range->endOffset - $range->startOffset);

        return match ($code) {
            'markdown-strong-double-star' => preg_replace('/^\*\*(.*)\*\*$/s', '*$1*', $text),
            'markdown-strikethrough-double-tilde' => preg_replace('/^~~(.*)~~$/s', '{~$1~}', $text),
            'deprecated-bare-strike' => preg_replace('/^~(.*)~$/s', '{~$1~}', $text),
            'deprecated-bare-highlight' => preg_replace('/^=(.*)=$/s', '{=$1=}', $text),
            'djot-emphasis-underscore' => preg_replace('/^_(.*)_$/s', '/$1/', $text),
            'djot-intraword-underscore' => preg_replace('/^_(.*)_$/s', '{/$1/}', $text),
            'djot-subscript-tilde' => preg_replace('/^~(.*)~$/s', '{,$1,}', $text),
            'djot-superscript-caret' => preg_replace('/^\^(.*)\^$/s', '{^$1^}', $text),
            'heading-closing-hashes' => '',
            'djot-plus-bullet' => preg_replace('/^\+/', '-', $text),
            'thematic-break-spelling' => '***',
            default => null,
        };
    }
}
