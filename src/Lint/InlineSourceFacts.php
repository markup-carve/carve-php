<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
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

    private static function attributeHost(NodeType $type): bool
    {
        return match ($type) {
            NodeType::Autolink, NodeType::Code, NodeType::Comment, NodeType::CriticComment,
            NodeType::Delete, NodeType::Emphasis, NodeType::FootnoteRef, NodeType::Highlight,
            NodeType::Image, NodeType::InlineExtension, NodeType::InlineFootnote, NodeType::Insert,
            NodeType::Link, NodeType::LiteralInline, NodeType::Math, NodeType::Span,
            NodeType::Strike, NodeType::Strong, NodeType::Subscript, NodeType::Superscript,
            NodeType::Symbol, NodeType::Underline => true,
            default => false,
        };
    }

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
            if ($type === 'link') {
                $children = Support::kids($node);
                $last = $children !== [] ? end($children) : null;
                $from = $last !== null ? (Support::bounds($last)[1] ?? $bounds[0]) : $bounds[0];
                $open = strpos($source, '](', $from);
                if ($open !== false && $open < $bounds[1]) {
                    $masks[] = [$open + 2, $bounds[1]];

                    continue;
                }
            }
            if (self::attributeHost($node->type()) && ($node->attrs ?? null) !== null) {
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
        $children = Support::kids($node);
        $last = $children !== [] ? end($children) : null;
        $from = $last !== null ? (Support::bounds($last)[1] ?? $bounds[0]) : $bounds[0];
        $allowEmpty = $node->type() === NodeType::Span || $node->type() === NodeType::InlineExtension;
        for ($at = strpos($source, '{', $from); $at !== false && $at < $limit; $at = strpos($source, '{', $at + 1)) {
            $end = AttributeParser::read($source, $at, $limit, new Attrs(), $allowEmpty);
            if ($end < 0) {
                continue;
            }
            while (($source[$end] ?? '') === '{') {
                $next = AttributeParser::read($source, $end, $limit, new Attrs(), $allowEmpty);
                if ($next < 0) {
                    break;
                }
                $end = $next;
            }
            if ($end === $limit) {
                $masks[] = [$at, $limit];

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
