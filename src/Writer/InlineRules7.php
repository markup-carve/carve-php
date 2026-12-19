<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;

/**
 * @internal
 */
trait InlineRules7
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_TEXT_SOFT_BREAK_AND_3 = [
        NodeType::Text,
        NodeType::SoftBreak,
        NodeType::HardBreak,
        NodeType::Link,
        NodeType::InlineFootnote,
    ];

    /**
     * Pair brackets in text across emphasis and other unbracketed nodes. Nested bracketed constructs own their pairs.
     * C2-W-094: a pair inside one text that forms a construct of its own (its label resolves, a link tail, label or
     * brace block follows, or a caret makes it a footnote) is no balanced text and keeps its backslashes.
     * C2-I-118: where the brackets inside reach the depth cap with the bracket around them, the read-back decides
     * them, as in carve-js; the conservative write pairs none.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     * @param array<string, true> $labels
     * @param bool $notes
     * @param bool $braces Whether a `}` may stand in the written leaf (`mayWriteBrace()`).
     * @param bool $capped Set where the brackets reach the depth cap.
     *
     * @return array<string, array<int, true>>
     */
    private function pairedBrackets(
        array $nodes,
        string $path,
        array $labels,
        bool $notes,
        bool $braces = true,
        bool &$capped = false,
    ): array {
        // No pair forms without an opening bracket.
        if (!$this->read->valuesHold($nodes, '[')) {
            return [];
        }
        $open = [];
        $nested = [];
        $paired = [];
        $deepest = 0;
        $walk = ['followed' => [], 'last' => null];
        $this->pairWalk($nodes, $path, $open, $nested, $paired, $labels, $notes, $deepest, $walk);
        foreach ($walk['followed'] as [$key, $offset, $close, $value]) {
            $literal = $value[$close + 1] === Atom::OPEN
                ? self::blankLabel($value, $close + 2, $key === $walk['last'])
                : !$braces;
            if ($literal) {
                $paired[$key][$offset] = true;
                $paired[$key][$close] = true;
            }
        }

        if ($deepest + 1 < Tables::INLINE_DEPTH) {
            return $paired;
        }
        if ($this->w->text->conservative) {
            return [];
        }
        $capped = true;
        $this->w->text->undecided = true;

        return $paired;
    }

    /**
     * Whether a `}` may stand in the written leaf: in its strings, in an attribute block, or in the braced form or the
     * syntax of a node other than text, a break, a link or an inline footnote.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function mayWriteBrace(array $nodes): bool
    {
        foreach ($nodes as $node) {
            $type = $this->read->kind($node);
            // A text of its value alone, as most are.
            if ($this->read->bareText($node)) {
                if (str_contains($this->read->value($node), Marks::RBRACE)) {
                    return true;
                }

                continue;
            }
            if (
                !in_array($type, self::KINDS_TEXT_SOFT_BREAK_AND_3, true)
                || $this->read->has($node, 'attrs') || $this->read->textHolds($node, Marks::RBRACE, 'children')
                || $this->mayWriteBrace($this->read->childList($node))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-I-072, C2-I-079: whether the label a `[` glued behind a pair opens at `$at` is blank, so the pair forms no full
     * or collapsed reference and stays text (carve-js `referenceReading`). The bare label ends at the first `]`, or at
     * the closer of the bracket where the text is the last of its content; a comment or a later node leaves it open.
     */
    private static function blankLabel(string $value, int $at, bool $last): bool
    {
        $end = strcspn($value, Atom::CLOSE . Shape::PERCENT, $at) + $at;
        if (($value[$end] ?? '') === Shape::PERCENT || ($end === strlen($value) && !$last)) {
            return false;
        }

        return $end > $at && strspn($value, " \t\n", $at, $end - $at) === $end - $at;
    }

    /**
     * The walk of `pairedBrackets()`. A method, not a closure that captures itself: that closure is a reference cycle,
     * and one per bracketed node held a long paragraph's memory until the cycle collector ran (carve-php#5722).
     *
     * @param array<mixed> $list
     * @param string $base
     * @param array<int, array{string, int}> $open
     * @param array<int, bool> $nested
     * @param array<string, array<int, true>> $paired
     * @param array<string, true> $labels
     * @param bool $notes
     * @param int $deepest The most brackets open at once so far.
     * @param array{followed: array<array{string, int, int, string}>, last: string|null} $walk The pairs that form only
     *   by the bracket or brace behind them, and the last node walked.
     */
    private function pairWalk(
        array $list,
        string $base,
        array &$open,
        array &$nested,
        array &$paired,
        array $labels,
        bool $notes,
        int &$deepest,
        array &$walk,
    ): void {
        foreach ($list as $at => $node) {
            if (!$node instanceof Node) {
                continue;
            }
            $type = $this->read->kind($node);
            $key = $base . '/' . $at;
            $walk['last'] = $key;
            if ($type === NodeType::Text) {
                $value = $this->read->value($node);
                self::pairText($value, $key, $open, $nested, $paired, $labels, $notes, $deepest, $walk);
            } elseif ($type === NodeType::Ruby) {
                // C2-A-175: pair text stands in the bracket around the ruby, each base before its annotation.
                foreach ($this->rubyTexts($node, $key) as $at => $texts) {
                    $this->pairWalk($texts, $at, $open, $nested, $paired, $labels, $notes, $deepest, $walk);
                }
            } elseif (!in_array($type, self::BARRIERS, true) && $this->read->children($node) !== null) {
                $children = $this->read->childList($node);
                $this->pairWalk($children, $key . '/children', $open, $nested, $paired, $labels, $notes, $deepest, $walk);
            }
        }
    }

    /**
     * The base and annotation lists of the ruby `$node` at `$key`, by path, in written order.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $key
     *
     * @return array<string, array<mixed>>
     */
    private function rubyTexts(Node $node, string $key): array
    {
        $lists = [];
        foreach ($this->read->nodes($node, 'pairs') ?? [] as $k => $pair) {
            foreach (['base', 'annotation'] as $slot) {
                $list = $this->read->nodes($pair, $slot);
                if ($list !== null) {
                    $lists["{$key}/pairs/{$k}/{$slot}"] = $list;
                }
            }
        }

        return $lists;
    }

    /**
     * The brackets of one text for `pairedBrackets()`. `$nested` runs beside `$open` and marks an open `[` that holds a
     * closed pair.
     *
     * @param string $value
     * @param string $key
     * @param array<int, array{string, int}> $open
     * @param array<int, bool> $nested
     * @param array<string, array<int, true>> $paired
     * @param array<string, true> $labels
     * @param bool $notes
     * @param int $deepest The most brackets open at once so far.
     * @param array{followed: array<array{string, int, int, string}>, last: string|null} $walk
     */
    private static function pairText(
        string $value,
        string $key,
        array &$open,
        array &$nested,
        array &$paired,
        array $labels,
        bool $notes,
        int &$deepest,
        array &$walk,
    ): void {
        // Only brackets act; the text between them is skipped whole.
        $brackets = Atom::OPEN . Atom::CLOSE;
        for ($i = strcspn($value, $brackets), $n = strlen($value); $i < $n; $i += 1 + strcspn($value, $brackets, $i + 1)) {
            if ($value[$i] === Atom::OPEN) {
                $open[] = [$key, $i];
                $nested[] = false;
                $deepest = max($deepest, count($open));
            } elseif ($value[$i] === Atom::CLOSE && $open !== []) {
                [$other, $offset] = array_pop($open);
                $inner = array_pop($nested) === true;
                if ($nested !== []) {
                    $nested[count($nested) - 1] = true;
                }
                $forms = $other === $key ? self::pairForms($value, $offset, $i, $inner ? [] : $labels, $notes) : self::LITERAL_PAIR;
                if ($forms === self::FOLLOWED_PAIR) {
                    $walk['followed'][] = [$key, $offset, $i, $value];
                }
                if ($forms !== self::LITERAL_PAIR) {
                    continue;
                }
                $paired[$other][$offset] = true;
                $paired[$key][$i] = true;
            }
        }
    }

    /**
     * @param string $value
     * @param int $open
     * @param int $close
     * @param array<string, true> $labels None for a pair around another pair: a key holds no bare bracket.
     * @param bool $notes
     *
     * @return int `FORMED_PAIR`, `LITERAL_PAIR`, or `FOLLOWED_PAIR` where only the `[` or `{` behind it may form one.
     */
    private static function pairForms(string $value, int $open, int $close, array $labels, bool $notes): int
    {
        if ($notes && (($value[$open + 1] ?? '') === Atom::CARET || ($open > 0 && $value[$open - 1] === Atom::CARET))) {
            return self::FORMED_PAIR;
        }
        if ($labels !== [] && isset($labels[Chars::fold(substr($value, $open + 1, $close - $open - 1))])) {
            return self::FORMED_PAIR;
        }
        $next = $value[$close + 1] ?? '';
        if ($next === Atom::TAIL) {
            return self::FORMED_PAIR;
        }
        // C2-I-072, C2-I-075: a label glued to the pair forms a reference, resolved or not; the `]` that closes it may
        // be written after this text. C2-I-078: a label that starts with a caret or an at-sign is none, and the pair is
        // tested as a shortcut. C2-I-064: a brace glued to the pair may open its attribute block.
        if ($next === Marks::LBRACE || ($next === Atom::OPEN && !isset(Position::REFERENCE_PADDING[$value[$close + 2] ?? '']))) {
            return self::FOLLOWED_PAIR;
        }

        return self::LITERAL_PAIR;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string
     */
    private function link(Node $node, string $path, Context $c): string
    {
        $raw = $this->rawReference($node, $path, $c);
        if ($raw !== null) {
            if ($this->w->plan !== null) {
                $this->w->planLinkRaw[$path] = $raw;
            }

            return $raw;
        }
        $children = $this->read->childList($node);
        // C2-W-074: `[](/u)` is an empty link; a collapsed or shortcut reference with no text has no label to read,
        // while the full form carries its label behind the empty pair (C2-W-075).
        if ($children === [] && ($this->read->string($node, 'refForm') ?? 'full') !== 'full') {
            $this->w->lose($path, 'link', null);

            return '';
        }
        $inner = $this->inside($children, $path . '/children', $c);
        // C2-W-125 case five: a caret at the start of link text would read as a footnote reference.
        if (
            $this->noteDepth === 0 && !isset($this->caseEightLinks[$path]) && !isset($this->w->caseEightLinks[$path])
            && !$this->keyIsContent($node)
            && $this->leadsWithCaretText($children)
            && str_starts_with($this->w->repairTrace?->decode($inner)['source'] ?? $inner, Atom::CARET)
        ) {
            $inner = '\\' . $inner;
        }

        $key = $this->read->string($node, 'key');
        if (in_array($this->read->string($node, 'refForm'), Position::CONTENT_KEYS, true) && $key !== null) {
            $inner = $this->keySpelled($inner, $key, $children);
        }

        $tail = $this->target($node, $this->read->str($node, 'href'), $c, $path);
        if ($this->w->plan !== null) {
            $this->w->planLinkTail[$path] = $tail;
        }

        return '[' . $inner . ']' . $tail;
    }

    /**
     * C2-W-125 case eight: a text `^[` stays bare before a later link whose text is a lone caret, so the `]` that closed
     * it early takes the backslash. Only the first such link behind the closers keeps its caret bare, since a later bare
     * caret could pair with it; not a collapsed or shortcut reference, which spells its caret through its key. Another
     * node between leaves the case to the rounds.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     */
    private function markCaseEightLinks(array $nodes, string $path): void
    {
        $caretLinks = [];
        foreach ($nodes as $at => $node) {
            if ($node instanceof Link && $this->caretText($node)) {
                $caretLinks[$at] = $node;
            }
        }
        if ($caretLinks === []) {
            return;
        }
        $depth = 0;
        $closers = false;
        foreach ($nodes as $at => $node) {
            $type = $this->read->kind($node);
            $value = $type === NodeType::Text ? $this->read->string($node, 'value') : null;
            if ($value !== null) {
                self::scanTextNote($value, $depth, $closers);
            } elseif (isset($caretLinks[$at]) && $closers) {
                if (!in_array($this->read->string($caretLinks[$at], 'refForm'), Position::CONTENT_KEYS, true)) {
                    $this->caseEightLinks[$path . '/' . $at] = true;
                }
                $depth = 0;
                $closers = false;
            } elseif ($type !== NodeType::SoftBreak && $type !== NodeType::HardBreak) {
                $depth = 0;
                $closers = false;
            }
        }
    }

    /**
     * With its closers escaped a text `^[` stays open, so each `]` at its own depth closes it early.
     *
     * @param string $value
     * @param int $depth
     * @param bool $closers
     */
    private static function scanTextNote(string $value, int &$depth, bool &$closers): void
    {
        $n = strlen($value);
        for ($i = strcspn($value, Atom::NOTE . Atom::CLOSE); $i < $n; $i += 1 + strcspn($value, Atom::NOTE . Atom::CLOSE, $i + 1)) {
            if ($depth === 0 && $value[$i] === Atom::CARET && ($value[$i + 1] ?? '') === Atom::OPEN) {
                $depth = 1;
                $closers = false;
                $i++;
            } elseif ($depth > 0 && $value[$i] === Atom::OPEN) {
                $depth++;
            } elseif ($depth === 1 && $value[$i] === Atom::CLOSE) {
                $closers = true;
            } elseif ($depth > 1 && $value[$i] === Atom::CLOSE) {
                $depth--;
            }
        }
    }

    /**
     * A link whose text is a lone caret: `^a` or `^ a` would read as a footnote key, and the rounds decide those.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function caretText(Node $node): bool
    {
        $children = $this->read->childList($node);
        $only = count($children) === 1 ? $children[0] : null;

        return $node instanceof Link && $only instanceof ReadonlyText
            && $this->read->string($only, 'value') === Atom::CARET;
    }

    /**
     * The content of a collapsed or shortcut reference as its key spells it. A marked write respells its decoded content,
     * so it spells the key as the bare write does (C2-W-088). C2-W-075: the key spelling is taken only where it reads
     * alone as the reference, so a content the rounds escaped keeps their backslashes otherwise (carve-js `labelLike`).
     *
     * @param string $inner
     * @param string $key
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     */
    private function keySpelled(string $inner, string $key, array $children): string
    {
        $trace = $this->w->repairTrace;
        $plain = $trace?->decode($inner)['source'] ?? $inner;
        $like = Chars::fold($plain) === $key ? null : $this->labelLike($plain, $key, $children);
        if ($like === null) {
            return $inner;
        }

        return $trace === null ? $like : $trace->respelled($inner, $plain, $like) ?? $inner;
    }

    /**
     * C2-W-075: the first spelling of the content that folds to the key and reads back as the reference, or null.
     *
     * @param string $content
     * @param string $key
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     */
    private function labelLike(string $content, string $key, array $children): ?string
    {
        $shape = null;
        foreach ([self::escapedLike($content, $key), self::spacedLike($content, $key), $key] as $candidate) {
            $read = $candidate === null ? null : $this->collapsedShape($candidate, $key);
            // The inline read alone numbers no footnote; the resolution stage does that.
            if ($read !== null && $read === ($shape ??= $this->treeShape($children, false))) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * C2-I-078, C2-I-079: a collapsed or shortcut reference whose key, its content, starts with a caret; the writer spells
     * that caret through the key.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function keyIsContent(Node $node): bool
    {
        $key = $this->read->string($node, 'key');

        return in_array($this->read->string($node, 'refForm'), Position::CONTENT_KEYS, true) && $key !== null
            && str_starts_with($key, Atom::CARET);
    }

    /**
     * Drops the kept `collapsedShape()` results, so each outer write starts without those of the last.
     */
    public function forgetCollapsedReads(): void
    {
        $this->collapsedReads = [];
        $this->collapsedBytes = 0;
    }

    /**
     * The shape of the children of `[$candidate][]` read inside its brackets, with no definitions, where it reads as one
     * link with the key `$key`; null otherwise.
     *
     * @param string $candidate
     * @param string $key
     */
    private function collapsedShape(string $candidate, string $key): ?string
    {
        $memo = $key . "\0" . $candidate;
        if (array_key_exists($memo, $this->collapsedReads)) {
            return $this->collapsedReads[$memo];
        }
        $source = '[' . $candidate . '][]';
        $read = InlineRunner::parse($source, self::lineSpans($source), new InlineContext());
        $link = count($read) === 1 ? $read[0] : null;
        $shape = $link !== null && $link->type === 'link' && ($link->f['key'] ?? null) === $key
            ? self::shape($link->children ?? [])
            : null;
        $this->collapsedBytes += strlen($memo) + strlen($shape ?? '');
        if ($this->collapsedBytes > self::COLLAPSED_BYTES) {
            $this->collapsedReads = [];
            $this->collapsedBytes = strlen($memo) + strlen($shape ?? '');
        }

        return $this->collapsedReads[$memo] = $shape;
    }

    /**
     * C2-I-001, C2-I-079: the content with a backslash before each ASCII punctuation character that the key escapes and
     * none before one it holds bare, where the two differ in nothing else than those and the whitespace the fold
     * collapses; null otherwise.
     *
     * @param string $content
     * @param string $key
     *
     * @return string|null
     */
    private static function escapedLike(string $content, string $key): ?string
    {
        $out = '';
        $k = 0;
        $n = strlen($content);
        $at = 0;
        while ($at < $n) {
            $ch = $content[$at];
            if ($ch === ' ' || $ch === "\t" || $ch === "\n") {
                $end = $at + strspn($content, " \t\n", $at);
                $out .= substr($content, $at, $end - $at);
                // The fold drops the space at the start and at the end of a label and makes one of each run between.
                $k = $k > 0 && $end < $n && ($key[$k] ?? '') === ' ' ? $k + 1 : $k;
                $at = $end;

                continue;
            }
            $pair = self::escapePair($content, $at, $key, $k);
            if ($pair !== null) {
                $out .= $pair;
                $k += strlen($pair);
                $at += 2;

                continue;
            }
            // A backslash the writer left bare before a letter takes one where the key holds an escaped backslash.
            $escape = ($key[$k] ?? '') === Atom::ESCAPE && ($key[$k + 1] ?? '') === $ch && Text::isPunct($ch);
            if (!$escape && ($key[$k] ?? '') !== $ch) {
                return null;
            }
            $out .= $escape ? '\\' . $ch : $ch;
            $k += $escape ? 2 : 1;
            $at++;
        }

        return $k === strlen($key) && Chars::fold($out) === $key ? $out : null;
    }

    /**
     * A backslash pair of the content at `$at` as the key spells it at `$k`: kept where the key holds it, the backslash
     * dropped where the key holds the punctuation character bare (C2-I-001); null where neither.
     *
     * @param string $content
     * @param int $at
     * @param string $key
     * @param int $k
     *
     * @return string|null
     */
    private static function escapePair(string $content, int $at, string $key, int $k): ?string
    {
        $next = $content[$at + 1] ?? '';
        if ($content[$at] !== Atom::ESCAPE || $next === '') {
            return null;
        }
        if (substr($key, $k, 2) === Atom::ESCAPE . $next) {
            return '\\' . $next;
        }

        return $next !== Atom::ESCAPE && ($key[$k] ?? '') === $next && Text::isPunct($next) ? $next : null;
    }

    /**
     * C2-I-079: the key with each space replaced by the matching space run between the words of the content, so that a
     * line break of the content stays; null where the counts differ.
     *
     * @param string $content
     * @param string $key
     *
     * @return string|null
     */
    private static function spacedLike(string $content, string $key): ?string
    {
        $runs = [];
        $n = strlen($content);
        $at = strspn($content, " \t\n");
        while ($at < $n) {
            $length = strspn($content, " \t\n", $at);
            if ($length === 0) {
                $at++;

                continue;
            }
            if ($at + $length < $n) {
                $runs[] = substr($content, $at, $length);
            }
            $at += $length;
        }
        $words = explode(' ', $key);
        if (count($words) !== count($runs) + 1 || array_filter($runs, static fn (string $run): bool => $run !== ' ') === []) {
            return null;
        }
        $out = $words[0];
        foreach ($runs as $i => $run) {
            $out .= $run . $words[$i + 1];
        }

        return $out;
    }
}
