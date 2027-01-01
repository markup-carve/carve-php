<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\QuoteRule;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Writer\Check\PlacedLines;

/**
 * @internal
 */
trait InlineRules9
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_SOFT_BREAK_HARD_BREAK = [NodeType::SoftBreak, NodeType::HardBreak];

    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_SOFT_BREAK = [NodeType::SoftBreak];

    /**
     * @var array{\MarkupCarve\Carve\Ast\Node, string}|null The last quote written, and the kind it reads back as.
     */
    private ?array $lastQuote = null;

    /**
     * C2-I-104, C2-I-105: a straight quote takes its direction from the character before it, and a single quote before
     * an ASCII digit or between two word characters is the apostrophe. A node beside it is no word character. A quote
     * node of the other kind reads back as that kind.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return string
     */
    private function smart(Node $node, string $path): string
    {
        $source = $this->read->str($node, 'source');
        if (!isset(Atom::QUOTE_MARKS[$source])) {
            // C2-W-078: a run character beside the node can lengthen or change its run.
            $afterRun = isset(self::SMART_RUN[$this->visibleLast]) && $this->before !== null
                && $this->before instanceof ReadonlyText;
            if ($afterRun || isset(self::SMART_RUN[$this->visibleNext])) {
                $this->w->smartRun = true;
            }

            return $source;
        }
        $prev = $this->before;
        $prev = $prev instanceof Node ? $prev : null;
        $prevType = $this->read->kind($prev);
        // C2-I-104: the content of a node starts with nothing before it; behind another node the reader sees a quote
        // glyph, a no-break space, a line break, or what closes a quote as a letter does (`Finisher::NODE_END`).
        $before = match ($prevType) {
            null, NodeType::SoftBreak, NodeType::HardBreak, NodeType::NonBreakingSpace => -1,
            NodeType::Text, NodeType::Abbreviation => $this->visibleLast,
            NodeType::SmartPunctuation => in_array($this->readQuote($prev), ['left_single_quote', 'left_double_quote'], true)
                ? 0x201C : 0x110000,
            default => 0x110000,
        };
        $kind = $this->read->str($node, 'kind');
        $readKind = $this->quoteKind($source, $before);
        $this->lastQuote = [$node, $readKind];
        if ($readKind !== $kind) {
            $this->w->lose($path, 'smart_punctuation', 'kind');
            // C2-A-098: the kind gives the glyph, and an apostrophe has that of a right single quote.
            if (Tables::SMART_GLYPHS[$readKind] !== (Tables::SMART_GLYPHS[$kind] ?? null)) {
                $this->w->lose($path, 'smart_punctuation', 'glyph');
            }
        }

        return $source;
    }

    /**
     * The kind that the sign before a quote reads back as, which can differ from the supplied one.
     *
     * @param \MarkupCarve\Carve\Ast\Node|null $sign
     */
    private function readQuote(?Node $sign): string
    {
        return $this->lastQuote !== null && $this->lastQuote[0] === $sign ? $this->lastQuote[1] : $this->read->str($sign, 'kind');
    }

    /**
     * C2-I-104: what a quote at `$at` sees behind it, as `QuoteRule` reads it.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     */
    private function quoteNeighbor(array $nodes, int $at): int
    {
        for ($k = $at + 1; isset($nodes[$k]); $k++) {
            $node = $nodes[$k];
            if ($node instanceof Comment || ($node instanceof ReadonlyText && $node->value === '')) {
                continue;
            }
            if ($node instanceof ReadonlyText) {
                return Chars::at($node->value, 0);
            }

            return match ($this->read->kind($node)) {
                NodeType::SoftBreak, NodeType::HardBreak, NodeType::NonBreakingSpace => 0x20,
                NodeType::SmartPunctuation => Chars::at($this->read->str($node, 'source'), 0),
                default => QuoteRule::NODE,
            };
        }

        return -1;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return string
     */
    private function mention(Node $node, string $path): string
    {
        if ($this->read->has($node, 'label')) {
            $this->w->lose($path, 'mention', 'label');
        } elseif (($this->read->string($node, 'kind') ?? 'user') !== 'user') {
            $this->w->lose($path, 'mention', 'kind');
        }

        return Atom::MENTION . ($this->read->str($node, 'target'));
    }

    /**
     * C2-W-124: with a format that no marker spells, the node reads back as a code span and a text. The read-back finds
     * that, but not beside the report of a field of the node.
     */
    private function rawInline(Node $node, string $path, Context $c): string
    {
        if ($this->read->hasAny($node, UnhostedFields::TEXT_FIELDS) && !$this->spellsRawFormat($node)) {
            $this->w->lose($path, 'raw_inline', null);
        }

        return $this->spanValue($node, $path, $c, '') . Position::RAW_SUFFIX . $this->read->str($node, 'format') . '}';
    }

    /**
     * C2-B-225: whether a marker spells the format of the raw span.
     */
    private function spellsRawFormat(Node $node): bool
    {
        $name = '/^[' . Tables::RAW_NAME_FIRST . '][' . Tables::RAW_NAME_REST . ']*+$/D';

        return preg_match($name, $this->read->str($node, 'format')) === 1;
    }

    /**
     * C2-W-116, C2-A-216: the target in angle brackets; the email form is its text.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string
     */
    private function autolink(Node $node, string $path, Context $c): string
    {
        $supplied = $this->read->str($node, 'href');
        $href = $this->pipedValue($node, $path, $c, $supplied, 'href');
        if (!$this->read->has($node, 'text')) {
            return '<' . $href . '>';
        }
        $text = $this->read->str($node, 'text');
        $isMail = str_starts_with($href, 'mailto:');
        if ($supplied !== 'mailto:' . $text) {
            // C2-W-124: a destination that no autolink spells loses the node, not the text in it alone.
            $isSpelled = $isMail ? Scanner::isEmail(substr($supplied, 7)) : Scanner::isUrl($supplied);
            $this->w->lose($path, 'autolink', $isSpelled ? 'text' : null);
        }

        return '<' . ($isMail ? substr($href, 7) : $href) . '>';
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return string
     */
    private function xref(Node $node, string $path): string
    {
        if ($this->read->has($node, 'display')) {
            $this->w->lose($path, 'xref', 'display');
        }

        return '</#' . ($this->read->str($node, 'key')) . '>';
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return string
     */
    private function abbreviation(Node $node, string $path): string
    {
        $key = $this->read->str($node, 'key');
        // C2-W-117: without a definition of its key the word reads back as text.
        if (!isset($this->w->abbreviations[$key])) {
            $this->w->lose($path, 'abbreviation', null);
        }

        return $key;
    }

    /**
     * C2-W-059: a braced comment, or a line comment at the end of its line.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string
     */
    private function comment(Node $node, string $path, Context $c, int $next): string
    {
        $braced = $this->read->string($node, 'form') === Position::COMMENT_FORM;
        // A line comment outside a cell writes its line feeds as spaces below, so it reads back as a comment.
        $value = $braced || $c->inCell ? $this->cellValue($node, $path, $c, $this->read->value($node)) : $this->read->value($node);
        $value = $this->pipedValue($node, $path, $c, $value, 'value');
        if ($braced) {
            if ($value === '') {
                return Marks::COMMENT_OPEN . Marks::COMMENT_CLOSE;
            }
            if (!$c->inCell && !$c->inLineBlock && preg_match(PlacedLines::BLANK_LINE, $value) === 1) {
                // C2-W-124: a blank line ends the paragraph, so the comment itself does not read back.
                $this->w->lose($path, 'comment', null);
            } elseif ($this->laterLineOpens($value, ' ' . Marks::COMMENT_CLOSE, $c)) {
                // C2-W-005, C2-A-074: where a padded line reads as a block opener, the value stands glued to the marks.
                $glued = !str_starts_with($value, ' ') && !str_ends_with($value, ' ');
                if (!$glued || $this->laterLineOpens($value, Marks::COMMENT_CLOSE, $c)) {
                    $this->w->lose($path, 'comment', 'value');
                }
                if ($glued) {
                    return Marks::COMMENT_OPEN . $value . Marks::COMMENT_CLOSE;
                }
            }

            $pad = str_starts_with($value, "\n") ? '' : ' ';

            return Marks::COMMENT_OPEN . $pad . $value . ' ' . Marks::COMMENT_CLOSE;
        }
        $kept = rtrim($value, " \t");
        if ($kept !== $value || str_contains($kept, "\n") || (!$c->inCell && str_ends_with($kept, "\r"))) {
            $this->w->lose($path, 'comment', 'value');
        }
        // C2-I-023: a line comment starts at the start of a line or after whitespace, which it takes with it, so a
        // space a node spells before it (the `\ ` of a non-breaking space) does not count. The first node of an inner
        // list stands behind the source of the outer one, whose blank serves.
        $led = $c->last === 32 && str_ends_with($path, '/0');
        $lead = $led || $c->last === -1 || $c->last === 10 ? '' : ' ';

        $written = $lead . ($kept === '' ? Shape::LINE_COMMENT : Shape::LINE_COMMENT . ' ' . str_replace("\n", ' ', $kept));

        $behind = $next === -1 ? $this->visibleNext : $next;

        // C2-W-022: no blank ends a line.
        return $behind === 10 || $behind === -1 ? rtrim($written, " \t") : $written;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string
     */
    private function criticComment(Node $node, string $path, Context $c): string
    {
        $value = $this->pipedValue($node, $path, $c, $this->cellValue($node, $path, $c, $this->read->value($node)), 'value');
        if ($value === '') {
            // C2-W-116, C2-I-063: `{##}` reads back as text.
            $this->w->lose($path, 'critic_comment', null);
        } elseif ($this->laterLineOpens($value, Marks::EDITORIAL_CLOSE, $c)) {
            $this->w->lose($path, 'critic_comment', 'value');
        }

        return Marks::EDITORIAL_OPEN . $value . Marks::EDITORIAL_CLOSE;
    }

    /**
     * The verbatim value of a cell with the pipes of `ValuePipes`; the field is lost where one takes a backslash.
     */
    private function pipedValue(Node $node, string $path, Context $c, string $value, string $field): string
    {
        $spelled = $c->valuePipes->in($value);
        if ($spelled !== $value) {
            $this->w->lose($path, Kinds::name($node), $field);
        }

        return $spelled;
    }

    /**
     * C2-B-014: a later line of a comment value, its last line with the closing marks, can interrupt the paragraph.
     */
    private function laterLineOpens(string $value, string $close, Context $c): bool
    {
        if ($c->inCell || $c->inLineBlock || !str_contains($value, "\n")) {
            return false;
        }
        $lines = array_slice(explode("\n", $value), 1);
        $last = count($lines) - 1;
        foreach ($lines as $at => $line) {
            if ($this->w->text->opensBlock($at === $last ? $line . $close : $line, $c)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next
     *
     * @return string|null
     */
    private function extension(Node $node, string $path, Context $c, int $next): ?string
    {
        $name = $this->read->str($node, 'name');
        $text = $this->read->inlineSourceText($node);
        $this->replaced = null;
        // C2-X-023, C2-X-049, C2-W-006: a source form is tested where it stands.
        if ($this->barsSource()) {
            if ($text !== null || str_contains($name, Position::QUALIFIED_NAME_SEPARATOR)) {
                return null;
            }
            $this->w->lose($path, NodeType::InlineExtension->value, null);
        }
        if (!str_contains($name, Position::QUALIFIED_NAME_SEPARATOR)) {
            if ($text !== null) {
                return $this->placedSource($text, $c);
            }
            $c->last = Atom::OPEN_CODE;
            $this->loseCommentBeforeCloser($node, $path, $c->bareBreaks || $c->hardLines);

            return Atom::COLON . $name . $this->bracketed(Atom::EXTENSION_TAIL, $node, $path, $c, false);
        }
        if ($text !== null) {
            // C2-X-023, C2-X-049
            if (ExtensionSource::readsBack($node, $text, $this->w->extensions, $this->w, $path)) {
                $placed = $this->placedSource($text, $c);
                if (
                    $placed === $text || !$node instanceof InlineExtension
                    || (new CellSource($this->w))->readsBack($node, $placed, $path)
                ) {
                    return $placed;
                }
            }
        }

        return null;
    }

    /**
     * C2-W-098: in a cell each pipe outside a code span takes a backslash.
     */
    private function placedSource(string $text, Context $c): string
    {
        return $c->inCell && str_contains($text, '|') ? ValuePipes::Splitting->in($text) : $text;
    }

    /**
     * C2-W-117: the name `$out` in a table cell, where a pipe would split the row. The name of a tag or a mention ends
     * in front of it; a node that reads back as text keeps it with a backslash.
     */
    private function inRow(NodeType $type, string $out, Context $c): string
    {
        $at = $c->inCell ? strpos($out, '|') : false;
        if ($at === false) {
            return $out;
        }
        $isText = $type === NodeType::Symbol || Chars::isWord($this->visibleLast);
        $cut = $isText ? '' : rtrim(substr($out, 1, $at - 1), Atom::NAME_TRIM . '\\ ');

        return $cut === '' ? ValuePipes::Splitting->in($out) : $out[0] . $cut;
    }

    /**
     * Whether no extension starts behind the character before: a letter or number (C2-I-090), or the colon that ends a
     * symbol, which takes no backslash (C2-I-129).
     */
    private function barsSource(): bool
    {
        return Chars::isWord($this->visibleLast) || ($this->visibleLast === 0x3A && $this->before instanceof Symbol);
    }

    /**
     * C2-I-024, C2-W-117: a line comment takes the closing bracket and a hard-break backslash on its line, so one that
     * no bare line end follows in the content has no spelling. A tree with an extension is not compared on read-back,
     * so the loss is reported here.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param bool $bareBreaks
     *
     * @return void
     */
    private function loseCommentBeforeCloser(Node $node, string $path, bool $bareBreaks): void
    {
        $ends = $bareBreaks ? self::KINDS_SOFT_BREAK_HARD_BREAK : self::KINDS_SOFT_BREAK;
        $children = array_values($this->read->childList($node));
        foreach ($children as $at => $child) {
            if (!$child instanceof Comment || $this->read->string($child, 'form') !== 'line') {
                continue;
            }
            $after = $children[$at + 1] ?? null;
            if (!$this->read->isAny($after, $ends)) {
                $this->w->lose($path . '/children/' . $at, 'comment', null);
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return string
     */
    private function citations(Node $node, string $path): string
    {
        $this->w->lose($path, 'citation_group', null);

        return $this->read->str($node, 'raw');
    }
}
