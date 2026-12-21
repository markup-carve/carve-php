<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Block\IncludeShape;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Block\TableBuilder;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * @internal
 */
trait TextFormatRules5
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_IMAGE_COMMENT_SOFT_BREAK_HARD_BREAK = [
        NodeType::Image,
        NodeType::Comment,
        NodeType::SoftBreak,
        NodeType::HardBreak,
    ];

    /**
     * @var int
     */
    private const LINE_STARTS_KEPT = 1024;

    /**
     * The longest line kept, so the cache holds at most `LINE_STARTS_KEPT` times this many bytes of keys.
     *
     * @var int
     */
    private const LINE_STARTS_LINE_BYTES = 512;

    /**
     * The block starts `nestedOpeners()` parsed, by line: the parse reads the line alone, without options or scope.
     *
     * @var array<string, array<int, true>>
     */
    private array $keptLineStarts = [];

    /**
     * C2-W-146: `unattached-caption` reads a line without its line comment, so a comment alone behind the caret and its
     * blanks is no content the rule reports (carve-js#5201).
     *
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return bool
     */
    protected function onlyLineCommentBehind(Context $c): bool
    {
        if ($c->flat === null || $c->here < 0) {
            return false;
        }
        $at = $c->here + 1 + strspn($c->flat, " \t", $c->here + 1);
        $node = ($c->flat[$at] ?? '') === "\0" && ($c->flatTypes[$at] ?? null) === NodeType::Comment ? $c->flatNodes[$at] ?? null : null;

        return $this->read->string($node, 'form') === 'line';
    }

    /**
     * Test the text before adding the break marker. A literal backslash is content.
     */
    public static function isBreakOnlyCaptionCaret(string $value, bool $inCaption, bool $beforeHardBreak): bool
    {
        return $inCaption && $beforeHardBreak && preg_match('/^\^ [ \t]*$/D', $value) === 1;
    }

    protected static function canOpenBlockAtLineStart(string $value, Context $c): bool
    {
        if (self::isBreakOnlyCaptionCaret($value, $c->inCaption, $c->beforeHardBreak)) {
            return false;
        }

        // A line block has no paragraph block openers. Only a comment fence can
        // still claim its following lines inside the block, and a caret line takes its backslash (C2-W-146).
        return $c->lineStart && (!$c->inLineBlock || str_starts_with($value, Shape::COMMENT_FENCE) || $value[0] === Shape::CAPTION);
    }

    /**
     * A line of marks such as `* * *` is a list or quote marker before another block opener, which takes its own
     * escape (C2-W-088).
     *
     * @param string $line
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array<int, true>
     */
    protected function markerLineOpeners(string $line, Context $c): array
    {
        return strlen($line) > 1 && str_contains(Shape::BULLETS . Shape::CONTINUE
            . Shape::QUOTE, $line[0]) ? $this->nestedOpeners($line, 0, $c) : [];
    }

    /**
     * C2-W-088: the escapes of the block openers that the parse of a line that opens a block starts behind its first
     * opener, on the same line, at the character C2-W-090 escapes.
     *
     * @param string $line
     * @param int $mark The offset the line's own opener takes.
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return array<int, true>
     */
    protected function nestedOpeners(string $line, int $mark, Context $c): array
    {
        $starts = $this->lineStarts($line, $c);
        $own = [];
        foreach (array_keys($starts) as $at) {
            if ($at <= $mark) {
                continue;
            }
            if (ctype_alnum($line[$at])) {
                $at += strcspn($line, self::PUNCT, $at);
            } elseif (substr($line, $at, 2) === Tables::SMART_SOURCES['en_dash']) {
                $at++;
            }
            if (
                $at < strlen($line) && self::isPunct($line[$at])
                && ($at === 0 || $line[$at] !== $line[$at - 1] || $line[$at] === Atom::HYPHEN)
            ) {
                $own[$at] = true;
            }
        }

        return $own;
    }

    /**
     * @return array<int, true>
     */
    private function lineStarts(string $line, Context $c): array
    {
        $starts = $this->keptLineStarts[$line] ?? null;
        if ($starts !== null) {
            return $starts;
        }
        $c->writerState?->chargeRepair($c->textPath, 'nested-opener', $line . "\n");
        $starts = [];
        self::blockStarts((new ReadbackParse())->tree($line . "\n", true), strlen($line), $starts, new NodeRead());
        if (strlen($line) > self::LINE_STARTS_LINE_BYTES) {
            return $starts;
        }
        if (count($this->keptLineStarts) >= self::LINE_STARTS_KEPT) {
            $this->keptLineStarts = [];
        }
        $this->keptLineStarts[$line] = $starts;

        return $starts;
    }

    /**
     * The offsets on the first line where a block of `$node` other than a paragraph starts.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param int $length
     * @param array<int, true> $starts
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     *
     * @return void
     */
    protected static function blockStarts(AstNode $node, int $length, array &$starts, NodeRead $read): void
    {
        foreach ($read->childList($node) as $child) {
            $start = $read->pos($child)?->startOffset;
            if ($start === null || $start >= $length) {
                continue;
            }
            $type = $child->type();
            if ($type !== NodeType::Paragraph) {
                $starts[$start] = true;
            }
            // The table opener protects the whole row. Cell content does not open a block on this line.
            if ($type !== NodeType::Table && !$read->holdsInlines($type)) {
                self::blockStarts($child, $length, $starts, $read);
            }
        }
    }

    /**
     * The rest of the line behind the text as the bare write spells it, so the line test reads the whole line
     * (C2-B-118, C2-B-166): a verbatim node by its spelling, a span by its mark and text, another node by its first
     * character where its strings hold no backtick; no closing mark is a pipe. Null where the leaf does not tell.
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string|null
     */
    protected function restOfLine(string $value, Context $c): ?string
    {
        if ($c->flat === null || $c->here < 0) {
            return null;
        }
        $flat = $c->flat;
        $n = strlen($flat);
        $rest = '';
        for ($i = $c->here + strlen($value); $i < $n; $i++) {
            // The text up to the next node or line end is taken whole.
            $run = strcspn($flat, "\0\n", $i);
            $rest .= substr($flat, $i, $run);
            $i += $run;
            if ($i >= $n || $flat[$i] === "\n") {
                break;
            }
            $spelled = $c->flatAtoms[$i] ?? $this->nodeOnLine($i, $c);
            if ($spelled === null) {
                return null;
            }
            $break = strpos($spelled, "\n");
            if ($break !== false) {
                return $rest . substr($spelled, 0, $break);
            }
            $rest .= $spelled;
        }

        return $rest === '' ? null : $rest;
    }

    /**
     * The spelling of the node at offset `$i` of the flat leaf as far as the line test needs it, a line feed where the
     * line ends inside it; null where it does not tell.
     *
     * @param int $i
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string|null
     */
    protected function nodeOnLine(int $i, Context $c): ?string
    {
        $node = $c->flatNodes[$i] ?? null;
        if ($node === null) {
            return null;
        }
        $spelled = $this->nodeSpelling($node, $c->flatTypes[$i] ?? null, $c->flatFirst[$i] ?? -1);

        // The brace block follows the node's spelling on its line.
        return $spelled === null || !$this->read->has($node, 'attrs') ? $spelled : $spelled . BraceBlock::of($node);
    }

    /**
     * The spelling of a node on its line without its brace block, as `nodeOnLine()` reads it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param int $first
     *
     * @return string|null
     */
    protected function nodeSpelling(AstNode $node, ?NodeType $type, int $first): ?string
    {
        if ($type !== null && in_array($type, self::TICK_ATOMS, true)) {
            return $type === NodeType::RawInline ? null : $this->verbatimSpelling($node, $type);
        }
        if ($first <= 0 || $first >= 0x80) {
            return null;
        }
        // C2-B-166: a line comment ends its line, and a row line keeps it as the row's comment.
        if ($type === NodeType::Comment && $this->read->string($node, 'form') === 'line') {
            // As Inline::comment() writes it: trailing blanks dropped, line feeds as spaces.
            $value = str_replace("\n", ' ', rtrim($this->read->value($node), " \t"));

            return ' %%' . ($value !== '' ? ' ' . $value : '') . "\n";
        }
        if (Inline::spanMark($type->value ?? '') !== null) {
            $inner = $this->spanText($this->read->without($node, 'attrs'));
            if ($inner !== null) {
                return chr($first) . $inner . 'x';
            }
        }
        // A backtick the node spells before any break stands on the line, which is all a backtick fence asks; a code
        // span inside spells its own.
        $tick = $this->tickOnLine($node);
        if ($tick !== null) {
            return chr($first) . ($tick ? 'x`' : 'x');
        }

        return $this->read->textHolds($node, '`') ? null : chr($first) . 'x';
    }

    /**
     * Whether the node spells a backtick on its first line: in a text, a verbatim node, an alt, the key of a
     * reference, the destination of an inline link or an attribute value. Null where a break comes first.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool|null
     */
    protected function tickOnLine(AstNode $node): ?bool
    {
        $type = $this->read->kind($node);
        if ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
            return null;
        }
        if (in_array($type, self::TICK_ATOMS, true)) {
            return true;
        }
        $found = $this->tickInFields($node);
        if ($found !== false) {
            return $found;
        }
        foreach ($this->read->childList($node) as $child) {
            $found = $this->tickOnLine($child);
            if ($found !== false) {
                return $found;
            }
        }

        return $this->read->attrsHold($node, '`') ? true : false;
    }

    /**
     * The `tickOnLine()` of the string fields a node spells before its content ends.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return bool|null
     */
    protected function tickInFields(AstNode $node): ?bool
    {
        $target = $this->read->string($node, $this->read->has($node, 'refForm') ? 'key' : 'href');
        foreach ([$this->read->string($node, 'value'), $this->read->alt($node), $target] as $field) {
            $found = $field !== null ? self::tickBeforeBreak($field) : false;
            if ($found !== false) {
                return $found;
            }
        }

        return false;
    }

    /**
     * @param string $value
     *
     * @return bool|null Whether a backtick comes before the first line feed; null where the line feed comes first.
     */
    protected static function tickBeforeBreak(string $value): ?bool
    {
        $tick = strpos($value, Atom::TICK);
        if ($tick === false) {
            return false;
        }
        $break = strpos($value, "\n");

        return $break !== false && $break < $tick ? null : true;
    }

    /**
     * The spelling of a code span, math or literal node; null for a raw node, whose format follows the span.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     *
     * @return string|null
     */
    protected function verbatimSpelling(AstNode $node, NodeType $type): ?string
    {
        $code = $this->read->string($node, 'value');
        if ($code === null) {
            return null;
        }
        $format = $this->read->string($node, 'format');

        return match ($type) {
            NodeType::Math => ($this->read->bool($node, 'display') === true ? Atom::DISPLAY : Atom::MATH),
            NodeType::LiteralInline => Atom::LITERAL,
            default => '',
        } . Inline::codeSpan($code) . ($type === NodeType::RawInline && is_string($format) ? Position::RAW_SUFFIX . $format . '}' : '');
    }

    /**
     * The text a paired or braced span holds, a break as a line feed and other markup as `x`; null where a verbatim
     * node or another node that holds a backtick stands in it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return string|null
     */
    protected function spanText(AstNode $node): ?string
    {
        $flat = '';
        $owners = [];
        $shielded = [];
        if (!$this->planNodes([$node], '', $flat, $owners, false, $shielded)) {
            return null;
        }

        return strtr(substr($flat, 1, -1), "\1", 'x');
    }

    /**
     * The openers of C2-W-092 that read on any line of a paragraph: a fence run, a star line, a `{{` line, a table row
     * and, on the first line of content that goes on, an attribute line.
     *
     * @param string $value
     * @param string $line
     * @param bool $eol
     * @param bool $first Whether the line is the first of its paragraph.
     * @param bool $attaches
     *
     * @return bool
     */
    protected static function anyLine(string $value, string $line, bool $eol, bool $first, bool $attaches): bool
    {
        $len = strlen($line);

        return match ($value[0]) {
            Shape::COLON, Shape::PERCENT, Shape::TICK => LineShapes::isFenceLine($line, 0, $len),
            Shape::STAR => self::starLine($value),
            Marks::LBRACE => $eol && $first && self::braceLine($value, $attaches),
            Shape::PIPE => !$eol || TableBuilder::split($line, 0, $len) !== null,
            default => false,
        };
    }

    /**
     * C2-B-147, C2-B-157, C2-B-158: whether the leaf before the text holds nothing but blanks, line breaks, images,
     * display math and comments, so that it may still be a block image or a math block.
     */
    protected static function mayTakeCaption(Context $c): bool
    {
        if ($c->flat === null || $c->here < 0) {
            return false;
        }
        for ($k = 0; $k < $c->here; $k++) {
            $ch = $c->flat[$k];
            if ($ch === ' ' || $ch === "\t" || $ch === "\n") {
                continue;
            }
            $type = $ch === "\0" ? $c->flatTypes[$k] ?? null : null;
            $node = $c->flatNodes[$k] ?? null;
            $display = $type === NodeType::Math
                && (($node instanceof Math && $node->display)
                    || str_starts_with($c->flatAtoms[$k] ?? '', Atom::DISPLAY));
            if (!$display && !in_array($type, self::KINDS_IMAGE_COMMENT_SOFT_BREAK_HARD_BREAK, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-I-028: where every line of the leaf above a line comment is a whole attribute block, they read as attribute
     * lines and the comment starts a block of its own; the bare parse holds the same text, so the first brace takes the
     * backslash without a kind (C2-W-125 case one). Only line comments may follow.
     */
    protected static function attributeLinesBeforeComment(Context $c): bool
    {
        return $c->leafNodes !== null && $c->textPath === $c->leafPath . '/0' && self::attributeLinesAboveComment($c->leafNodes);
    }

    /**
     * `attributeLinesBeforeComment()` for the inline nodes of a leaf.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     */
    public static function attributeLinesAboveComment(array $nodes): bool
    {
        $read = new NodeRead();
        $line = '';
        $lines = 0;
        $count = count($nodes);
        for ($at = 0; $at < $count; $at++) {
            $node = $nodes[$at];
            $type = $read->kind($node);
            $value = $type === NodeType::Text ? $read->string($node, 'value') : null;
            if ($value !== null) {
                $line .= $value;
            } elseif ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $text = rtrim($line, " \t");
                if ($text === '' || $text[0] !== Marks::LBRACE || !LineShapes::attributeLine($text, 0, strlen($text), new Attrs())) {
                    return false;
                }
                $lines++;
                $line = '';
            } elseif ($type === NodeType::Comment && $read->string($node, 'form') === 'line' && $line === '' && $lines > 0) {
                return self::onlyLineComments($nodes, $at);
            } else {
                return false;
            }
        }

        return false;
    }

    /**
     * Whether the leaf nodes from `$at` on are line comments, each at the start of a line.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param int $at
     */
    protected static function onlyLineComments(array $nodes, int $at): bool
    {
        $read = new NodeRead();
        $count = count($nodes);
        for ($start = true; $at < $count; $at++) {
            $node = $nodes[$at];
            $type = $read->kind($node);
            if ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $start = true;
            } elseif ($start && $type === NodeType::Comment && $read->string($node, 'form') === 'line') {
                $start = false;
            } else {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-B-156: `{{` and `}}` around a whole line. C2-B-090: an attribute line, which attaches only to a block below it,
     * so only on the first line of content that goes on. Neither interrupts a paragraph (C2-N-002), so only a first line.
     *
     * @param string $value
     * @param bool $attaches
     *
     * @return bool
     */
    protected static function braceLine(string $value, bool $attaches): bool
    {
        if (str_starts_with($value, Shape::INCLUDE_OPEN) && IncludeShape::parse($value, 0, strlen($value)) !== null) {
            return true;
        }

        return $attaches && LineShapes::attributeLine($value, 0, strlen($value), new Attrs());
    }

    protected static function starLine(string $value): bool
    {
        return substr_count($value, Shape::STAR) >= Shape::BREAK_MIN && trim($value, Shape::STAR . " \t") === '';
    }
}
