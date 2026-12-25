<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use LogicException;
use MarkupCarve\Carve\Extension\QuoteGlyphs;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\QuoteRule;
use MarkupCarve\Carve\Node;
use function array_slice;
use function count;
use function is_array;
use function is_string;
use function strlen;

/**
 * C2-T-061: replaces straight quotes, hyphen runs and three-dot runs in the prose text of a tree with literal glyphs.
 * Only `text` nodes change; code, raw, math, autolinks, destinations and attributes are other nodes or fields.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class TreeTypography
{
    /**
     * @var string
     */
    private const URL = '(?<![\p{L}\p{N}_])(?:https?:\/\/|www\.)[^\s"\'<>]+(?:\'(?=[\p{L}\p{N}])[^\s"\'<>]*)*';

    /**
     * @var string
     */
    private const PUNCTUATION = '["\']|-{2,}|\.{3,}';

    private QuoteGlyphs $quotes;

    /**
     * @param string $locale Matched as C2-X-075.
     *
     * @throws \LogicException
     */
    public function __construct(string $locale)
    {
        // The definition of `bundle()` carries the locale's glyphs (C2-X-075); no override is passed.
        $quotes = (SmartQuotes::bundle($locale)->definitions()[0] ?? null)?->quotes;
        if ($quotes === null) {
            throw new LogicException('carve.smartQuotes has no quote glyphs');
        }
        $this->quotes = $quotes;
    }

    /**
     * Transforms `$tree` in place; the caller passes a fresh copy.
     */
    public function apply(Node $tree): void
    {
        $this->node($tree, new TypographyContext(), -1);
    }

    private function node(Node $node, TypographyContext $context, int $following): void
    {
        if ($node->type === 'text') {
            $value = $node->f['value'] ?? '';
            $node->f['value'] = $this->prose(is_string($value) ? $value : '', $context, $following, null);
        } else {
            $this->boundaryAfter($node, $context);
        }
        if ($node->children !== null) {
            $this->children(array_values($node->children));
        }
        $this->fieldSlots($node->f);
    }

    /**
     * Every list of nodes in the fields is a slot; opaque fields hold no nodes once decoded.
     *
     * @param \MarkupCarve\Carve\Node|array<DecodedValue> $value
     */
    private function fieldSlots(Node|array $value): void
    {
        if ($value instanceof Node) {
            $this->children([$value]);

            return;
        }
        if ($value === []) {
            return;
        }
        if (array_is_list($value) && $value[0] instanceof Node) {
            $this->children(array_values(array_filter($value, static fn ($item): bool => $item instanceof Node)));

            return;
        }
        foreach ($value as $item) {
            if ($item instanceof Node || is_array($item)) {
                $this->fieldSlots($item);
            }
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Node> $children
     */
    private function children(array $children): void
    {
        $following = $this->following($children);
        $context = new TypographyContext();
        $count = count($children);
        for ($index = 0; $index < $count;) {
            $end = $index + 1;
            while ($children[$index]->type === 'text' && $end < $count && $children[$end]->type === 'text') {
                $end++;
            }
            if ($end === $index + 1) {
                $this->node($children[$index], $context, $following[$index]);
            } else {
                $this->textRun(array_slice($children, $index, $end - $index), $context, $following[$end - 1]);
            }
            $index = $end;
        }
    }

    /**
     * Adjacent text nodes read as one text, so a URL or a token split between them keeps its reading.
     *
     * @param array<int, \MarkupCarve\Carve\Node> $nodes
     * @param int $following
     * @param \MarkupCarve\Carve\Ast\TypographyContext $context
     */
    private function textRun(array $nodes, TypographyContext $context, int $following): void
    {
        $parts = [];
        $sources = [];
        $offset = 0;
        foreach ($nodes as $node) {
            $value = $node->f['value'] ?? '';
            $parts[] = is_string($value) ? $value : '';
            $offset += strlen(end($parts));
            $sources[] = $offset;
        }
        array_pop($sources);
        $joined = implode('', $parts);
        $run = new TypographyRun($this->urlRanges($joined), $sources);
        $value = $this->prose($joined, $context, $following, $run);
        $start = 0;
        $last = count($nodes) - 1;
        foreach ($nodes as $at => $node) {
            $finish = $at === $last ? strlen($value) : $run->outputs[$at];
            $node->f['value'] = substr($value, $start, $finish - $start);
            $start = $finish;
            $this->fieldSlots($node->f);
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Node> $children
     *
     * @return array<int, int> What a quote sees behind each child: a code point, -1 at the end of the slot, or
     *     `QuoteRule::NODE`.
     */
    private function following(array $children): array
    {
        $following = [];
        $next = -1;
        for ($index = count($children) - 1; $index >= 0; $index--) {
            $following[$index] = $next;
            $child = $children[$index];
            $value = $child->type === 'text' ? ($child->f['value'] ?? '') : null;
            if ($this->bracedComment($child) || $value === '') {
                continue;
            }
            $next = is_string($value) ? Chars::at($value, 0) : $this->nodeNeighbor($child);
        }

        return $following;
    }

    /**
     * What a quote sees at the start of a node other than text, as the parser reads its source (C2-I-104).
     */
    private function nodeNeighbor(Node $node): int
    {
        $source = match (NodeType::tryFrom($node->type)) {
            // Only a line comment gets here: it takes the whitespace before it and runs to the end of its line.
            NodeType::NonBreakingSpace, NodeType::SoftBreak, NodeType::HardBreak, NodeType::Comment => ' ',
            NodeType::SmartPunctuation => $node->f['source'] ?? '',
            default => '',
        };

        return is_string($source) && $source !== '' ? Chars::at($source, 0) : QuoteRule::NODE;
    }

    private function prose(string $value, TypographyContext $context, int $following, ?TypographyRun $run): string
    {
        $pattern = $run === null ? '/' . self::URL . '|' . self::PUNCTUATION . '/u' : '/' . self::PUNCTUATION . '/u';
        preg_match_all($pattern, $value, $matches, PREG_OFFSET_CAPTURE);
        $output = '';
        $end = 0;
        foreach ($matches[0] as [$token, $start]) {
            $between = substr($value, $end, $start - $end);
            $run?->map($end, $start, strlen($output), strlen($output) + strlen($between), false);
            $output .= $between;
            if ($between !== '') {
                $context->previous = Chars::before($between, strlen($between));
                $context->convertedOpener = false;
            }
            $end = $start + strlen($token);
            $next = $end < strlen($value) ? Chars::at($value, $end) : $following;
            [$glyph, $opened] = $this->punctuation($token, $context, $next, $run, $start);
            $run?->map($start, $end, strlen($output), strlen($output) + strlen($glyph), true);
            $output .= $glyph;
            $context->previous = Chars::before($glyph, strlen($glyph));
            $context->convertedOpener = $opened;
        }
        $tail = substr($value, $end);
        $run?->map($end, strlen($value), strlen($output), strlen($output) + strlen($tail), false);
        if ($tail !== '') {
            $context->previous = Chars::before($tail, strlen($tail));
            $context->convertedOpener = false;
        }

        return $output . $tail;
    }

    /**
     * @return array{0: string, 1: bool} The glyph and whether it opens a quote.
     */
    private function punctuation(string $token, TypographyContext $context, int $next, ?TypographyRun $run, int $start): array
    {
        $protected = $run === null ? 0 : $run->protectedPrefix($start, strlen($token));
        if ($protected === strlen($token)) {
            return [$token, false];
        }
        if ($token === '"' || $token === "'") {
            return $this->quote($token, $context, $next);
        }

        return [substr($token, 0, $protected) . $this->replacement(substr($token, $protected)), false];
    }

    /**
     * C2-I-104 and C2-I-105.
     *
     * @return array{0: string, 1: bool}
     */
    private function quote(string $mark, TypographyContext $context, int $next): array
    {
        $before = $context->previous;
        $digit = $next >= 0x30 && $next <= 0x39;
        if ($mark === "'" && ($digit || (Chars::isWord($before) && Chars::isWord($next)))) {
            return ['’', false];
        }
        $opens = $context->convertedOpener || QuoteRule::opens($before, $next);
        $glyph = match (true) {
            $mark === '"' => $opens ? $this->quotes->openDouble : $this->quotes->closeDouble,
            default => $opens ? $this->quotes->openSingle : $this->quotes->closeSingle,
        };

        return [$glyph, $opens];
    }

    private function boundaryAfter(Node $node, TypographyContext $context): void
    {
        if ($this->bracedComment($node)) {
            return;
        }
        $context->convertedOpener = false;
        $context->previous = QuoteRule::NODE;
        if ($node->type === 'non_breaking_space' || $node->type === 'soft_break' || $node->type === 'hard_break') {
            $context->previous = 0x20;

            return;
        }
        $kind = $node->f['kind'] ?? null;
        if ($node->type === 'smart_punctuation' && ($kind === 'left_double_quote' || $kind === 'left_single_quote')) {
            $glyph = $node->f['glyph'] ?? '';
            $context->previous = is_string($glyph) ? Chars::before($glyph, strlen($glyph)) : -1;
            $context->convertedOpener = true;
        }
    }

    private function bracedComment(Node $node): bool
    {
        return $node->type === 'comment' && ($node->f['form'] ?? null) === 'braced';
    }

    /**
     * C2-I-111 and C2-I-114; a URL token keeps its text and only a trailing three-dot run without a query or fragment
     * becomes an ellipsis.
     */
    private function replacement(string $token): string
    {
        if ($token !== '' && $token[0] === '-') {
            return $this->dashes(strlen($token));
        }
        if (preg_match('/^\.{3,}$/', $token) === 1) {
            return str_repeat('…', intdiv(strlen($token), 3)) . str_repeat('.', strlen($token) % 3);
        }
        $url = str_starts_with($token, 'http://') || str_starts_with($token, 'https://') || str_starts_with($token, 'www.');
        if ($url && strpbrk($token, '?#') === false && str_ends_with($token, '...')) {
            return substr($token, 0, -3) . '…';
        }

        return $token;
    }

    private function dashes(int $length): string
    {
        if ($length < 2) {
            return str_repeat('-', $length);
        }
        if ($length % 3 === 0) {
            return str_repeat('—', intdiv($length, 3));
        }
        if ($length % 2 === 0) {
            return str_repeat('–', intdiv($length, 2));
        }

        return '—' . $this->dashes($length - 3);
    }

    /**
     * @return array<int, array{0: int, 1: int}>
     */
    private function urlRanges(string $value): array
    {
        preg_match_all('/' . self::URL . '/u', $value, $matches, PREG_OFFSET_CAPTURE);
        $ranges = [];
        foreach ($matches[0] as [$token, $start]) {
            $trailing = strpbrk($token, '?#') === false && str_ends_with($token, '...') ? 3 : 0;
            $ranges[] = [$start, $start + strlen($token) - $trailing];
        }

        return $ranges;
    }
}
