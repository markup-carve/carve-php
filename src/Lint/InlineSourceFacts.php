<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;

/**
 * Source facts for inline lint rules, derived from parsed node boundaries.
 *
 * @internal
 */
final class InlineSourceFacts
{
    public function __construct(private Context $context)
    {
    }

    public static function hasInvalidBlock(string $source): bool
    {
        $length = strlen($source);
        $at = strpos($source, '{');
        $limit = -1;
        while ($at !== false) {
            if ($at >= $limit) {
                $feed = strpos($source, "\n", $at);
                $limit = $feed === false ? $length : $feed;
            }
            $end = AttributeParser::read($source, $at, $limit, new Attrs());
            // C2-I-040: an empty block is valid only in a span or extension run, so it stays a candidate.
            if ($end < 0 || strspn($source, ' ', $at + 1, $end - $at - 2) === $end - $at - 2) {
                return true;
            }
            $at = strpos($source, '{', $end);
        }

        return false;
    }

    /**
     * @var array<string, true>
     */
    private const TEXT_LEAVES = [
        'paragraph' => true,
        'caption' => true,
        'definition_term' => true,
        'heading' => true,
        'line' => true,
        'table_cell' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const OPAQUE = [
        'autolink' => true,
        'code' => true,
        'comment' => true,
        'critic_comment' => true,
        'footnote_ref' => true,
        'image' => true,
        'literal_inline' => true,
        'math' => true,
        'raw_inline' => true,
        'snippet_use' => true,
        'symbol' => true,
    ];

    /**
     * @param list<\stdClass> $lines
     */
    public function populate(array $lines): void
    {
        $context = $this->context;
        if (!str_contains($context->source, '{')) {
            return;
        }
        [$masks, $maxEnds] = $this->masks();
        $maskIndex = 0;
        $opens = [];
        $previousLeaf = null;
        foreach ($lines as $line) {
            if (!$line instanceof LineRecord) {
                continue;
            }
            if ($line->leaf_id !== $previousLeaf) {
                $opens = [];
                $previousLeaf = $line->leaf_id;
            }
            $scan = $line->text;
            while (isset($maxEnds[$maskIndex]) && $maxEnds[$maskIndex] <= $line->start) {
                $maskIndex++;
            }
            for ($i = $maskIndex; isset($masks[$i]) && $masks[$i][0] < $line->end; $i++) {
                [$from, $to] = $masks[$i];
                $a = max(0, $from - $line->start);
                $b = min(strlen($scan), $to - $line->start);
                if ($a < $b) {
                    $scan = substr_replace($scan, str_repeat("\0", $b - $a), $a, $b - $a);
                    if ($a === 0 && $b === strlen($scan)) {
                        break;
                    }
                }
            }
            $line->attribute_scan_text = $scan;
            if (!isset(self::TEXT_LEAVES[$line->leaf])) {
                continue;
            }
            for ($i = 0, $length = strlen($scan); $i < $length; $i++) {
                if ($scan[$i] === '[') {
                    $opens[] = $line->start + $i;
                } elseif ($scan[$i] === ']' && $opens !== []) {
                    array_pop($opens);
                    if (($scan[$i + 1] ?? '') === '{') {
                        $line->unformed_bracket_pair_ends[] = $line->start + $i + 1;
                    }
                }
            }
        }
    }

    /**
     * @return array{list<array{int, int}>, list<int>}
     */
    private function masks(): array
    {
        $context = $this->context;
        $source = $context->source;
        $masks = [];
        foreach ($context->layout->nodes() as $node) {
            $bounds = Support::bounds($node);
            if ($bounds === null) {
                continue;
            }
            $type = is_string($node['type'] ?? null) ? $node['type'] : '';
            if (isset(self::OPAQUE[$type])) {
                $masks[] = $bounds;
            } elseif ($type === 'link') {
                $children = $node['children'] ?? null;
                $last = is_array($children) && $children !== [] ? end($children) : null;
                $from = is_array($last) && is_string($last['type'] ?? null)
                    ? (Support::bounds($last)[1] ?? $bounds[0]) : $bounds[0];
                $open = strpos($source, '](', $from);
                if ($open !== false && $open < $bounds[1]) {
                    $masks[] = [$open + 2, $bounds[1]];
                }
            }
        }
        usort($masks, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $maxEnds = [];
        $lastEnd = 0;
        foreach ($masks as [, $end]) {
            $lastEnd = max($lastEnd, $end);
            $maxEnds[] = $lastEnd;
        }

        return [$masks, $maxEnds];
    }
}
