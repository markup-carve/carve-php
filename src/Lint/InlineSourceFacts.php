<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeMemo;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Inline\LinkTail;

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

    public function globSlash(Node $node): bool
    {
        $pending = Support::kids($node);
        while ($pending !== []) {
            $child = array_pop($pending);
            if (isset(self::OPAQUE[$child->type()->value])) {
                continue;
            }
            if ($child instanceof Text && $this->visibleSlash($child)) {
                return true;
            }
            $pos = Support::pos($child);
            if (
                $child->type() === NodeType::Emphasis && $pos !== null
                && ($this->context->source[$pos->startOffset] ?? '') === '/'
            ) {
                return true;
            }
            foreach (Support::kids($child) as $nested) {
                $pending[] = $nested;
            }
        }

        return false;
    }

    private function visibleSlash(Text $node): bool
    {
        $bounds = Support::bounds($node);
        if ($bounds === null) {
            return false;
        }
        $text = substr($this->context->source, $bounds[0], $bounds[1] - $bounds[0]);
        for ($i = 0, $end = strlen($text); $i < $end; $i++) {
            if ($text[$i] === '\\' || ($text[$i] === '{' && ($text[$i + 1] ?? '') === '/')) {
                $i++;
            } elseif ($text[$i] === '/' && ($text[$i + 1] ?? '') !== '}') {
                return true;
            }
        }

        return false;
    }

    public function hasInvalidBlock(): bool
    {
        $source = $this->context->source;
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
     * @param array<int, \stdClass> $lines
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
            // Append disjoint slices once, even for thousands of glued attribute blocks.
            $cursor = 0;
            $masked = '';
            for ($i = $maskIndex; isset($masks[$i]) && $masks[$i][0] < $line->end; $i++) {
                [$from, $to] = $masks[$i];
                $a = max($cursor, $from - $line->start);
                $b = min(strlen($scan), $to - $line->start);
                if ($a < $b) {
                    $masked .= substr($scan, $cursor, $a - $cursor) . str_repeat("\0", $b - $a);
                    $cursor = $b;
                }
            }
            if ($cursor > 0) {
                $scan = $masked . substr($scan, $cursor);
            }
            $line->attribute_scan_text = $scan;
            if (!isset(self::TEXT_LEAVES[$line->leaf])) {
                continue;
            }
            // Jumps from bracket to bracket: a loop over every byte of every text line cost lint about 5% (carve-php#7243).
            $length = strlen($scan);
            for ($i = strcspn($scan, '[]'); $i < $length; $i += 1 + strcspn($scan, '[]', $i + 1)) {
                if ($scan[$i] === '[') {
                    $opens[] = $line->start + $i;
                } elseif ($opens !== []) {
                    array_pop($opens);
                    if (($scan[$i + 1] ?? '') === '{') {
                        $line->unformed_bracket_pair_ends[] = $line->start + $i + 1;
                    }
                }
            }
        }
    }

    /**
     * @return array{array<int, array{int, int}>, array<int, int>}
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
            $type = $node->type()->value;
            if (isset(self::OPAQUE[$type])) {
                $masks[] = $bounds;

                continue;
            }
            if ($type === 'link' && !isset($node->refForm)) {
                $children = Support::kids($node);
                $last = $children !== [] ? end($children) : null;
                $from = $last !== null ? (Support::bounds($last)[1] ?? $bounds[0]) : $bounds[0];
                $open = strpos($source, '](', $from);
                if ($open !== false && $open < $bounds[1]) {
                    $end = $bounds[1];
                    if (isset($node->attrs) && $source[$end - 1] === '}') {
                        $tail = substr($source, $open + 1, $end - $open - 1);
                        $end = $open + 1 + ((new LinkTail($tail, strlen($tail)))->read(0)[2] ?? strlen($tail));
                        $this->attributeMasks($source, $node, [$end, $bounds[1]], $masks);
                    }
                    $masks[] = [$open + 2, $end];

                    continue;
                }
            }
            if (($node->attrs ?? null) !== null && in_array($node->type(), NodeType::INLINE, true)) {
                $this->attributeMasks($source, $node, $bounds, $masks);
            }
        }
        usort($masks, $this->byStart(...));

        $maxEnds = [];
        $lastEnd = 0;
        foreach ($masks as [, $end]) {
            $lastEnd = max($lastEnd, $end);
            $maxEnds[] = $lastEnd;
        }

        return [$masks, $maxEnds];
    }

    /**
     * Mask the parsed attribute suffix of a node without masking its content.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array{int, int} $bounds
     * @param array<int, array{int, int}> $masks
     */
    private function attributeMasks(string $source, Node $node, array $bounds, array &$masks): void
    {
        $limit = $bounds[1];
        $first = strpos($source, '{', $bounds[0]);
        if ($first === false || $first >= $limit) {
            return;
        }
        $nextBrace = strpos($source, '{', $first + 1);
        if (($nextBrace === false || $nextBrace >= $limit) && $source[$limit - 1] === '}') {
            $masks[] = [$first, $limit - 1];

            return;
        }
        $children = Support::kids($node);
        $last = $children !== [] ? end($children) : null;
        $from = $last !== null ? (Support::bounds($last)[1] ?? $bounds[0]) : $bounds[0];
        $allowEmpty = $node->type() === NodeType::Span || $node->type() === NodeType::InlineExtension;
        $memo = new AttributeMemo();
        $first = strpos($source, '{', max($from, $bounds[0]));
        for ($at = $first; $at !== false && $at < $limit; $at = strpos($source, '{', $at + 1)) {
            $end = AttributeParser::read($source, $at, $limit, new Attrs(), $allowEmpty, $memo);
            if ($end < 0) {
                continue;
            }
            // Each closing delimiter remains visible to a surrounding candidate (C2-W-107).
            $run = [[$at, $end - 1]];
            while ($end < $limit && $source[$end] === '{') {
                $next = AttributeParser::read($source, $end, $limit, new Attrs(), $allowEmpty, $memo);
                if ($next < 0) {
                    break;
                }
                $run[] = [$end, $next - 1];
                $end = $next;
            }
            if ($end === $limit) {
                array_push($masks, ...$run);

                return;
            }
        }
    }

    /**
     * @param array{int, int} $a
     * @param array{int, int} $b
     */
    private function byStart(array $a, array $b): int
    {
        return $a[0] <=> $b[0];
    }
}
