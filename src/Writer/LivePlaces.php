<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeMemo;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;

/**
 * Where a construct that the parse gave takes the backslash that turns it back into text.
 *
 * @internal
 */
final class LivePlaces
{
    /**
     * The nodes with their content in brackets.
     *
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const BRACKETED = [NodeType::Span, NodeType::Link, NodeType::InlineFootnote, NodeType::InlineExtension];

    /**
     * @var array<string, array<string, array<int>>>
     */
    private array $onHosts = [];

    /**
     * @var array<string, array<string, array<int>>>
     */
    private array $inRows = [];

    private readonly LiveKeys $keys;

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Writer\LinkMark $mark
     */
    public function __construct(private readonly string $source, private readonly LinkMark $mark)
    {
        $this->keys = new LiveKeys();
    }

    /**
     * The source with a backslash at each of `$constructs` that takes one, or null where none does.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs
     * @param \MarkupCarve\Carve\Writer\LiveTree $tree
     */
    public function escaped(array $constructs, LiveTree $tree): ?string
    {
        $places = [];
        $seen = [];
        foreach ($constructs as $construct) {
            if ($construct->range === null) {
                continue;
            }
            // One backslash each: many equal constructs on one host share their places.
            $shared = implode('-', $construct->range) . ' ' . $construct->part->name . ' ' . $construct->key;
            if (!$construct->hasOwnRange || $construct->part === LivePart::Attribute) {
                if (isset($seen[$shared])) {
                    continue;
                }
                $seen[$shared] = true;
            }
            $found = $construct->hasOwnRange ? $this->ofHost($construct, $construct->range, $tree)
                : array_slice($this->inRow($construct->range)[$construct->key] ?? [], $tree->count($construct->key));
            foreach ($found as $at) {
                $places[$at] = true;
            }
        }

        return $this->withBackslashes($places);
    }

    /**
     * The source with a backslash at each opener in the paragraphs of `$constructs`: brackets that nest deeper than a
     * parse reads only show once those above them are escaped.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs
     */
    public function blanket(array $constructs): ?string
    {
        $starts = array_map(static fn (LiveConstruct $construct): int => $construct->range[0] ?? 0, $constructs);
        sort($starts);
        $labels = $this->labelsOutside($starts);
        $places = [];
        $end = 0;
        foreach ($starts as $at) {
            if ($at < $end) {
                continue;
            }
            $start = max($end, (int)strrpos(substr($this->source, $end, $at - $end), "\n\n") + $end);
            $next = strpos($this->source, "\n\n", $at);
            $end = $next === false ? strlen($this->source) : $next;
            foreach ($this->openRanges($start, $end) as [$from, $to]) {
                preg_match_all('/\\\\.(*SKIP)(*FAIL)|[[{<]/s', substr($this->source, $from, $to - $from), $openers, PREG_OFFSET_CAPTURE);
                foreach ($openers[0] as [, $offset]) {
                    $places[$from + $offset] = true;
                }
            }
        }

        return $this->withBackslashes(array_diff_key($places, $labels));
    }

    /**
     * Where the definitions of the tree start, those of `$starts` left out. A footnote can hold a construct that is escaped.
     *
     * @param array<int> $starts
     *
     * @return array<int, int>
     */
    private function labelsOutside(array $starts): array
    {
        preg_match_all('/^\[[^\]\n]*\]:/m', $this->source, $labels, PREG_OFFSET_CAPTURE);

        return array_diff_key(array_flip(array_column($labels[0], 1)), array_flip($starts));
    }

    /**
     * @param array<int, true> $places
     */
    private function withBackslashes(array $places): ?string
    {
        if ($places === []) {
            return null;
        }
        ksort($places);
        $out = '';
        $from = 0;
        foreach (array_keys($places) as $at) {
            $out .= substr($this->source, $from, $at - $from) . '\\';
            $from = $at;
        }

        return $out . substr($this->source, $from);
    }

    /**
     * @param \MarkupCarve\Carve\Writer\LiveConstruct $construct
     * @param array{int, int} $range
     * @param \MarkupCarve\Carve\Writer\LiveTree $tree
     *
     * @return array<int>
     */
    private function ofHost(LiveConstruct $construct, array $range, LiveTree $tree): array
    {
        if ($construct->part === LivePart::Attribute) {
            $places = $this->hostAttributes($range)[$construct->key] ?? [];

            // The first of several in the source, which stands last here, can be the attribute of the tree: a next round
            // takes it if it is not.
            return $tree->count($construct->key) > 0 && count($places) > 1 ? array_slice($places, 0, -1) : $places;
        }
        [$start, $end] = $range;
        if ($construct->copiedEnd !== null) {
            return $this->behindCopied($construct, $start, $construct->copiedEnd, $tree);
        }
        $text = substr($this->source, $start, $end - $start);
        if ($construct->part === LivePart::Raw) {
            $at = strrpos($text, '{=');
        } elseif ($construct->type !== NodeType::Link && $construct->type !== NodeType::Image) {
            $at = $this->opener($text);
        } elseif ($construct->type === NodeType::Image && $this->mark === LinkMark::Bang) {
            $at = 0;
        } else {
            $at = $this->bracket($text, $tree);
        }

        return $at === false ? [] : [$start + $at];
    }

    /**
     * The citation takes the backslash where a node gave the brackets behind it, else the brackets do. In a node in
     * brackets the closing one takes it too: it would close that node.
     *
     * @param \MarkupCarve\Carve\Writer\LiveConstruct $construct
     * @param int $start
     * @param int $copiedEnd
     * @param \MarkupCarve\Carve\Writer\LiveTree $tree
     *
     * @return array<int>
     */
    private function behindCopied(LiveConstruct $construct, int $start, int $copiedEnd, LiveTree $tree): array
    {
        if ($tree->holdsBrackets($this->source, $copiedEnd)) {
            return [$start];
        }
        $above = $construct->place->above;
        while ($above !== null && !in_array($above->node->type(), self::BRACKETED, true)) {
            $above = $above->above;
        }
        $isClosed = $above !== null
            && preg_match('/\G\[[^\\\\\]]*+(?:\\\\.[^\\\\\]]*+)*+(?=\])/s', $this->source, $label, 0, $copiedEnd) === 1;

        return $isClosed ? [$copiedEnd, $copiedEnd + strlen($label[0])] : [$copiedEnd];
    }

    /**
     * The bracket of a link that takes the backslash. The brackets of a copied source stay, so there it is the one behind
     * them.
     */
    private function bracket(string $text, LiveTree $tree): int|false
    {
        $close = max(strrpos($text, ']('), strrpos($text, ']['));
        $open = $close === false ? false : strrpos(substr($text, 0, $close), '[');
        if ($open !== false && $tree->isCopiedTail(substr($text, $open, (int)$close + 1 - $open))) {
            return (int)$close + 1;
        }

        return $this->mark === LinkMark::Close ? $close : strpos($text, '[');
    }

    /**
     * The first character of the construct; an ordered marker takes the backslash at its delimiter.
     */
    private function opener(string $text): int|false
    {
        if (preg_match('/^[0-9A-Za-z]+(?=[.)])/', $text, $match) === 1) {
            return strlen($match[0]);
        }

        return $text !== '' && ctype_punct($text[0]) ? 0 : false;
    }

    /**
     * Where each attribute of a host stands: in the blocks at its end, else in the first block that holds it (an attribute
     * line).
     *
     * @param array{int, int} $range
     *
     * @return array<string, array<int>>
     */
    private function hostAttributes(array $range): array
    {
        $known = $range[0] . '-' . $range[1];
        if (isset($this->onHosts[$known])) {
            return $this->onHosts[$known];
        }
        $places = [];
        $blocks = $this->attributeBlocks($range[0], $range[1]);
        $from = $range[1];
        while ($blocks !== [] && end($blocks)[1] === $from) {
            [$from, , $keys] = array_pop($blocks);
            foreach ($keys as $key) {
                $places[$key][] = $from;
            }
        }
        foreach ($blocks as [$at, , $keys]) {
            foreach ($keys as $key) {
                // What starts a block is its own; the block at its end belongs to its last inline node.
                if ($at === $range[0] || !isset($places[$key])) {
                    $places[$key] = [$at];
                }
            }
        }

        return $this->onHosts[$known] = $places;
    }

    /**
     * Where the constructs of a range take a backslash, by their keys. A node of a joined row has no range of its own
     * (C2-A-158).
     *
     * @param array{int, int} $range
     *
     * @return array<string, array<int>>
     */
    private function inRow(array $range): array
    {
        $known = $range[0] . '-' . $range[1];
        if (isset($this->inRows[$known])) {
            return $this->inRows[$known];
        }
        $places = [];
        foreach ($this->openRanges($range[0], $range[1]) as [$from, $to, $code]) {
            $open = substr($this->source, $from, $to - $from);
            if ($code !== null && preg_match('/^\{=([^}\s]+)\}/', $open, $format) === 1) {
                $places[$this->keys->verbatim('raw ' . $format[1], str_replace('\\|', '|', $code))][] = $from;
            }
            foreach ($this->attributeBlocks($from, $to) as [$at, , $keys]) {
                foreach ($keys as $key) {
                    $places[$key][] = $at;
                }
            }
            preg_match_all('/\]\(([^)\s]*)/', $open, $links, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($links as $link) {
                foreach (['target ', 'image '] as $kind) {
                    $places[$kind . $link[1][0]][] = $from + $link[0][1];
                }
            }
        }

        return $this->inRows[$known] = $places;
    }

    /**
     * The attributes, raw formats and targets that the source can read as, in the order of the source.
     *
     * @return array<array{int, int, array<string>}> The start, the end and the keys of each.
     */
    public function spelledKeys(): array
    {
        $found = [];
        foreach ($this->attributeBlocks(0, strlen($this->source)) as [$at, $end, $keys]) {
            $found[$at][] = [$at, $end, $keys];
        }
        preg_match_all('/[`{]=([^}\s]+)/', $this->source, $formats, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($formats as [[$text, $at], [$format]]) {
            $found[$at][] = [$at, $at + strlen($text), ['raw ' . $format]];
        }
        preg_match_all('/(?:\]\(|<)([^)>\s]*)/', $this->source, $targets, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($targets as [[$text, $at], [$target]]) {
            $found[$at][] = [$at, $at + strlen($text), ['target ' . $target, 'image ' . $target]];
        }
        ksort($found);

        return array_merge(...$found);
    }

    /**
     * @return array<array{int, int, array<string>}> The start, the end and the keys of each block.
     */
    private function attributeBlocks(int $from, int $to): array
    {
        $memo = new AttributeMemo();
        $blocks = [];
        $at = strpos($this->source, '{', $from);
        while ($at !== false && $at < $to) {
            $attrs = new Attrs();
            $end = AttributeParser::read($this->source, $at, $to, $attrs, memo: $memo);
            if ($end > 0) {
                $blocks[] = [$at, $end, $this->keys->attributes($attrs->id, $attrs->classes, $attrs->pairs, $attrs->lang)];
            }
            $at = strpos($this->source, '{', $end > 0 ? $end : $at + 1);
        }

        return $blocks;
    }

    /**
     * The ranges outside code spans, each with the content of the span before it.
     *
     * @return array<array{int, int, string|null}>
     */
    private function openRanges(int $start, int $end): array
    {
        preg_match_all('/`+/', substr($this->source, $start, $end - $start), $match, PREG_OFFSET_CAPTURE);
        $runs = $match[0];
        $closers = [];
        $nextOfLength = [];
        for ($at = count($runs) - 1; $at >= 0; $at--) {
            $length = strlen($runs[$at][0]);
            $closers[$at] = $nextOfLength[$length] ?? null;
            $nextOfLength[$length] = $at;
        }
        $ranges = [];
        $from = $start;
        $code = null;
        for ($at = 0, $count = count($runs); $at < $count; $at++) {
            $open = $start + $runs[$at][1];
            $closer = $closers[$at];
            if ($closer === null || ($open > 0 && $this->source[$open - 1] === '\\')) {
                continue;
            }
            $ranges[] = [$from, $open, $code];
            $length = strlen($runs[$at][0]);
            $close = $start + $runs[$closer][1];
            $code = substr($this->source, $open + $length, $close - $open - $length);
            $from = $close + $length;
            $at = $closer;
        }
        $ranges[] = [$from, $end, $code];

        return $ranges;
    }
}
