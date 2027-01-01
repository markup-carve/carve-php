<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Block\Markers;
use MarkupCarve\Carve\Block\TableBuilder;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\QuoteRule;

/**
 * @internal
 */
trait InlineRules8
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string
     */
    private function image(Node $node, string $path, Context $c): string
    {
        // C2-W-011: `decorative: true` alone writes as `![](x)` with no report; an unknown alt is reported at the image.
        $decorative = $this->read->has($node, 'decorative');
        if ($decorative && ($this->read->bool($node, 'decorative') !== true || $this->read->has($node, 'alt'))) {
            $this->w->lose($path, 'image', 'decorative');
        } elseif (!$decorative && !$this->read->has($node, 'alt')) {
            $this->w->loseUnknownAlt($path);
        }
        if (!$this->read->has($node, 'src') && !$this->read->has($node, 'key')) {
            $this->w->loseUnknownSrc($path);
        }
        $raw = $this->rawReference($node, $path, $c);
        if ($raw !== null && AltSource::spells($raw, $node, $this->w->text->altReadback())) {
            return '!' . $raw;
        }
        $alt = $this->read->alt($node) ?? '';
        $form = $this->read->string($node, 'refForm');
        $key = $this->read->string($node, 'key');
        $collapsed = in_array($form, Position::CONTENT_KEYS, true);
        $spelled = $this->w->text->imageSpelling($alt, $collapsed ? null : ($key !== null ? '[k]' : '()'));
        if ($collapsed && $key !== null) {
            $spelled = $this->collapsedAlt($spelled, $alt, $key);
        }
        $spelled = (new AltLines())->escaped($spelled, $c->inCell);

        return '![' . $spelled . ']' . $this->target($node, $this->read->str($node, 'src'), $c, $path);
    }

    /**
     * C2-W-075: the alt text of a collapsed or shortcut image folds to its key (C2-I-079), or a spelling of it does.
     *
     * @param string $spelled
     * @param string $alt
     * @param string $key
     *
     * @return string
     */
    private function collapsedAlt(string $spelled, string $alt, string $key): string
    {
        if (Chars::fold($spelled) === $key) {
            return $spelled;
        }
        foreach ([self::escapedLike($spelled, $key), self::spacedLike($spelled, $key), $key] as $candidate) {
            if ($candidate !== null && AltSource::readsAsCollapsed($candidate, $key, $alt, $this->w->text->altReadback())) {
                return $candidate;
            }
        }

        return $spelled;
    }

    /**
     * C2-W-075, C2-W-084: the verbatim text of a reference, where the sidecar holds it.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string|null
     */
    private function rawReference(Node $node, string $path, Context $c): ?string
    {
        if (!$this->read->has($node, 'key')) {
            return null;
        }
        $raw = $this->w->entry($path)?->rawRef;

        return $raw === null ? null : self::verbatimReference($raw, $c->inCell);
    }

    /**
     * C2-W-022, C2-W-067: the verbatim text of a reference as written, with no blank before a line end, and with its
     * breaks folded to a space in a cell.
     */
    public static function verbatimReference(string $raw, bool $inCell): string
    {
        if (!str_contains($raw, "\n")) {
            return $raw;
        }
        if ($inCell) {
            return (string)preg_replace('/[ \t]*\n[ \t]*/', ' ', $raw);
        }

        return (string)preg_replace('/(?<!\\\\)[ \t]+\n/', "\n", $raw);
    }

    /**
     * C2-W-073, C2-W-074, C2-W-075: the link tail, or the label of a reference.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $href
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param string $path
     *
     * @return string
     */
    private function target(Node $node, string $href, Context $c, string $path): string
    {
        $key = $this->read->string($node, 'key');
        if ($key !== null) {
            return match ($this->read->string($node, 'refForm') ?? 'full') {
                'collapsed' => Atom::OPEN . Atom::CLOSE,
                'shortcut' => '',
                // C2-I-078: a label that starts with a caret or an at-sign is no reference label; the space folds away.
                default => Atom::OPEN . (isset(Position::REFERENCE_PADDING[$key[0] ?? ''])
                    ? ' ' : '') . self::labelText($key, $c) . Atom::CLOSE,
            };
        }
        $kind = Kinds::name($node);
        // C2-I-067: a destination holds no whitespace, so the bracket pair reads back as text.
        if (strpbrk($href, " \t\n") !== false) {
            $this->w->lose($path, $kind, null);
        }
        $tooltip = $this->read->string($node, 'tooltip');
        // C2-I-069: the tail stays on one line; a title with a line break folds to spaces and only that field is lost.
        if (is_string($tooltip) && preg_match('/\r\n?|\n/', $tooltip)) {
            $this->w->lose($path, $kind, 'tooltip');
            $tooltip = (string)preg_replace('/\r\n?|\n/', ' ', $tooltip);
        }
        $title = is_string($tooltip) ? ' ' . BraceBlock::quoted($tooltip, $c->inCell, $c->tickedTitles) : '';

        return '(' . self::destination($href, $c->inCell) . $title . ')';
    }

    /**
     * C2-B-224 leaves a footnote label out: its `\|` stays two characters, so the key is written as it is. A pipe
     * without a backslash before it ends the cell (C2-B-169), so in a cell such a key has no spelling.
     *
     * @param string $key
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     *
     * @return string
     */
    private function footnoteRef(string $key, string $path, Context $c): string
    {
        if ($c->inCell && preg_match('/(?<!\\\\)\\|/', $key) === 1) {
            $this->w->lose($path, 'footnote_ref', 'key');
        }

        return '[^' . self::labelText($key, $c, false) . ']';
    }

    /**
     * @param string $key
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param bool $pipes Whether a pipe in a cell takes its backslash (C2-W-098, C2-B-224).
     *
     * @return string
     */
    private static function labelText(string $key, Context $c, bool $pipes = true): string
    {
        if ($pipes && $c->inCell) {
            $key = str_replace(Shape::PIPE, Atom::ESCAPE . Shape::PIPE, $key);
        }

        return self::definitionLabel($key);
    }

    /**
     * C2-I-076, C2-I-079: a backslash at the end of a label would take its closing bracket; a space behind it folds away.
     *
     * @param string $key
     *
     * @return string
     */
    public static function definitionLabel(string $key): string
    {
        return self::backslashesBefore($key, strlen($key)) % 2 === 1 ? $key . ' ' : $key;
    }

    /**
     * C2-I-013: a destination reads only the escaped parenthesis and the escaped backslash.
     *
     * @param string $value
     * @param bool $pipes
     *
     * @return string
     */
    public static function destination(string $value, bool $pipes = false): string
    {
        // Only a parenthesis, a backslash or a pipe takes a backslash.
        if (strpbrk($value, '()\\|') === false) {
            return $value;
        }
        $unmatched = [];
        $open = [];
        $n = strlen($value);
        for ($i = 0; $i < $n; $i++) {
            if ($value[$i] === Atom::TAIL) {
                $open[] = $i;
            } elseif ($value[$i] === Atom::TAIL_END && array_pop($open) === null) {
                $unmatched[$i] = true;
            }
        }
        foreach ($open as $i) {
            $unmatched[$i] = true;
        }
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $ch = $value[$i];
            $next = $value[$i + 1] ?? ')';
            $cellPipe = $pipes && $ch === Shape::PIPE;
            $escapedBackslash = $ch === Atom::ESCAPE && (str_contains(Atom::TAIL
                . Atom::TAIL_END . Atom::ESCAPE, $next) || ($pipes && $next === Shape::PIPE));
            if (isset($unmatched[$i]) || $escapedBackslash || $cellPipe) {
                $out .= '\\';
            }
            $out .= $ch;
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $mark
     * @param bool $words
     */
    private function tailHoldsMark(Node $node, string $mark, bool $words): bool
    {
        $tail = $this->textTail($node);

        return $tail !== null && $this->holdsMark([$this->read->text($tail)], $mark, $words);
    }

    /**
     * C2-I-067: the tail of a link or image whose destination holds whitespace, which reads back as text.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     *
     * @return string|null
     */
    private function textTail(Node $node): ?string
    {
        $type = $this->read->kind($node);
        $href = match ($type) {
            NodeType::Image => $this->read->string($node, 'src'),
            NodeType::Link => $this->read->string($node, 'href'),
            default => null,
        };
        if ($href === null || $this->read->has($node, 'key') || strpbrk($href, " \t\n") === false) {
            return null;
        }
        $tooltip = $this->read->string($node, 'tooltip');

        return Atom::TAIL . $href
            . ($tooltip !== null ? ' ' . Position::OUTPUT_QUOTE . $tooltip . Position::OUTPUT_QUOTE : '') . Atom::TAIL_END;
    }

    /**
     * C2-W-077: the shortest backtick run that does not occur in the value, padded where the ends need it.
     *
     * @param string $value
     *
     * @return string
     */
    public static function codeSpan(string $value): string
    {
        $taken = [];
        if (preg_match_all('/`+/', $value, $m)) {
            foreach ($m[0] as $run) {
                $taken[strlen($run)] = true;
            }
        }
        $length = 1;
        while (isset($taken[$length])) {
            $length++;
        }
        $run = str_repeat('`', $length);
        $open = str_starts_with($value, Atom::TICK) ? $run . ' ' : $run;
        $close = str_ends_with($value, Atom::TICK) ? ' ' . $run : $run;

        $spelled = $open . $value . $close;

        return $spelled;
    }

    /**
     * C2-I-002: spaces and tabs at the end of a line and the indent of the next are no part of the content. A space
     * behind an odd run of backslashes stays.
     *
     * @param string $value
     *
     * @return bool
     */
    private static function losesLineEdges(string $value): bool
    {
        for ($at = strpos($value, "\n"); $at !== false; $at = strpos($value, "\n", $at + 1)) {
            $after = $value[$at + 1] ?? '';
            $before = $at > 0 ? $value[$at - 1] : '';
            if ($after === ' ' || $after === "\t" || $before === "\t") {
                return true;
            }
            if ($before === ' ' && self::backslashesBefore($value, $at - 1) % 2 === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Counts only the run ending at `$end`, so a value with many line feeds stays linear.
     *
     * @param string $value
     * @param int $end
     *
     * @return int
     */
    private static function backslashesBefore(string $value, int $end): int
    {
        $at = $end;
        while ($at > 0 && $value[$at - 1] === Atom::ESCAPE) {
            $at--;
        }

        return $end - $at;
    }

    /**
     * C2-W-124: with a format that no marker spells, the node reads back as a code span and a text. The read-back finds
     * that, but not beside the report of a field of the node.
     */
    private function rawInline(Node $node, string $path, Context $c): string
    {
        $format = $this->read->str($node, 'format');
        $hasField = $this->read->hasAny($node, UnhostedFields::TEXT_FIELDS);
        if ($hasField && preg_match('/^[' . Tables::RAW_NAME_FIRST . '][' . Tables::RAW_NAME_REST . ']*+$/D', $format) !== 1) {
            $this->w->lose($path, 'raw_inline', null);
        }

        return $this->spanValue($node, $path, $c, '') . Position::RAW_SUFFIX . $format . '}';
    }

    /**
     * C2-W-077, C2-W-117: a value that starts with a space and a backtick, or ends with a backtick and a space, has no
     * spelling.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param string $prefix
     *
     * @return string
     */
    private function spanValue(Node $node, string $path, Context $c, string $prefix): string
    {
        $kind = Kinds::name($node);
        $value = $node instanceof Code ? $this->codeValue($node, $path, $c) : $this->read->value($node);
        $value = $this->cellValue($node, $path, $c, $value, true);
        $spelling = $prefix . $this->w->text->codeSpan($value);
        if ($c->inLineBlock && !$c->inCell && str_contains($value, "\n")) {
            return $spelling;
        }
        $break = strpos($spelling, "\n");
        $firstLine = $break === false ? $spelling : substr($spelling, 0, $break);
        if ($c->lineStart && strspn($firstLine, Shape::TICK) >= Shape::CODE_MIN && $this->w->text->opensBlock($firstLine, $c, true)) {
            $this->w->lose($path, $kind, 'value');
        }
        if ($value === '') {
            // C2-W-116: an empty run pair reads back as text.
            $this->w->lose($path, $kind, null);
        } elseif (
            !$this->w->lostAt($path)
            && (str_starts_with($value, ' `') || str_ends_with($value, '` ') || self::losesLineEdges($value))
        ) {
            $this->w->lose($path, $kind, 'value');
        }

        return $spelling;
    }

    /**
     * The value of `$node` as it is written, which is reported where a blank line is joined. `$run` is the value of the
     * run of code spans that starts with it.
     */
    private function codeValue(Code $node, string $path, Context $c, ?string $run = null): string
    {
        $value = (new CodeValue($node->value))->joined();
        // C2-W-124: in a line block a line feed that stays loses the whole span.
        $isLost = $c->inLineBlock && !$c->inCell && str_contains($run ?? $value, "\n");
        if ($isLost && $node->value !== ($run ?? $value)) {
            $this->w->lose($path, NodeType::Code->value, null);
        } elseif ($value !== $node->value && !$this->w->lostAt($path)) {
            $this->w->lose($path, NodeType::Code->value, 'value');
        }

        return $value;
    }

    /**
     * C2-W-067: no form crosses a row of a pipe table, so a line feed in a cell is written as a space and reported.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param string $value
     * @param bool $span
     *
     * @return string
     */
    private function cellValue(Node $node, string $path, Context $c, string $value, bool $span = false): string
    {
        if (!str_contains($value, "\n")) {
            return $value;
        }
        $kind = Kinds::name($node);
        if (!$c->inCell) {
            if ($c->inLineBlock) {
                // C2-W-124: the line ending ends the line, so the node reads back as text.
                $this->w->lose($path, $kind, null);

                return $value;
            }
            if (str_contains($value, "\r\n") || (!$span && self::losesLineEdges($value))) {
                // The reader drops the CR of a line ending and, in a comment, the spaces and tabs around it.
                $this->w->lose($path, $kind, 'value');
            }
            if (!$span) {
                return $value;
            }

            if ($this->w->text->importing && $node->type() === NodeType::Code && self::losesLineEdges($value)) {
                $repaired = $this->repairImportedCodeEdges($value, $c);
                if ($repaired !== $value) {
                    $this->w->lose($path, $kind, 'value');
                    $value = $repaired;
                }
            }

            return $this->spellableSpanValue($path, $kind, $c, $value);
        }
        $this->w->lose($path, $kind, 'value');

        return str_replace("\n", ' ', $value);
    }

    /**
     * C2-I-002, C2-W-117: keep the code node and replace unreadable breaks.
     */
    private function repairImportedCodeEdges(string $value, Context $c): string
    {
        $parts = explode("\n", $value);
        $joined = $parts[0];
        $last = count($parts) - 1;
        $openers = [];
        for ($i = 1; $i <= $last; $i++) {
            $line = $parts[$i];
            if (self::losesLineEdges($parts[$i - 1] . "\n" . $line) || str_starts_with($line, Shape::LINE_COMMENT)) {
                $joined .= ' ' . $line;

                continue;
            }
            $start = $i;
            while ($i < $last && ($openers[$parts[$i]] ??= $this->interruptsImportedCode($parts[$i], $c))) {
                $i++;
            }
            if ($start === $i) {
                $joined .= "\n" . $line;

                continue;
            }
            // Adjacent openers may cease to interrupt when they share one line.
            $run = implode(' ', array_slice($parts, $start, $i - $start));
            $interrupts = $i === $start + 1 || $this->interruptsImportedCode($run . Atom::TICK, $c);
            $joined .= ($interrupts ? ' ' : "\n") . $run;
            $i--;
        }

        return $this->joinCompletedRows($joined);
    }

    private function interruptsImportedCode(string $line, Context $c): bool
    {
        return $this->mayInterruptOrdered($line, $c) || $this->w->text->opensBlock($line, $c);
    }

    /**
     * A join can complete a pipe row on the preceding line. Fold adjacent
     * completed rows together and keep the first safe suffix on that line.
     * Each fragment is examined once, even in a long chain of rows.
     */
    private function joinCompletedRows(string $joined): string
    {
        $lines = explode("\n", $joined);
        $last = count($lines) - 1;
        $result = $lines[0];
        $pending = false;
        for ($i = 1; $i <= $last; $i++) {
            $line = $lines[$i];
            $row = $i < $last && str_starts_with($line, Shape::PIPE)
                && TableBuilder::split($line, 0, strlen($line)) !== null;
            $join = $pending || ($row && $i > 1 && str_starts_with($lines[$i - 1], Shape::PIPE));
            $result .= ($join ? ' ' : "\n") . $line;
            $pending = $row;
        }

        return $result;
    }

    private function spellableSpanValue(string $path, string $kind, Context $c, string $value): string
    {
        $lines = array_slice(explode("\n", $this->w->text->codeSpan($value)), 1);
        $parts = explode("\n", $value);
        $separators = array_fill(0, count($parts) - 1, "\n");
        $last = count($lines) - 1;
        foreach ($lines as $at => $line) {
            $unsafe = false;
            if (str_starts_with(ltrim($line, " \t"), Shape::LINE_COMMENT)) {
                $this->w->lose($path, $kind, 'value');
                $unsafe = true;
            } elseif ($this->mayInterruptOrdered($line, $c)) {
                $this->w->lose($path, $kind, 'value');
                $unsafe = true;
            } elseif ($at === $last) {
                if (!$this->spellableFinalSpanLine($line, $c)) {
                    $this->w->lose($path, $kind, 'value');
                    $unsafe = $kind === NodeType::Code->value && $this->w->text->opensBlock($line, $c);
                }
            } elseif (trim($line, " \t") === '') {
                // C2-W-124: a blank line ends the paragraph, so the span itself does not read back.
                $this->w->lose($path, $kind, null);

                break;
            } elseif ($this->w->text->opensBlock($line, $c)) {
                $this->w->lose($path, $kind, 'value');
                $unsafe = true;
            }
            if ($unsafe) {
                $separators[$at] = ' ';
            }
        }

        return in_array(' ', $separators, true) ? $this->joinedLines($parts, $separators, $kind === NodeType::Code->value, $c) : $value;
    }

    /**
     * `$parts` with `$separators`, where a space gives way to its line feed again if the joined line opens no block. A math,
     * literal or raw span is tested with its closing run on each line, so it keeps the line feed before a table row.
     *
     * @param array<int, string> $parts
     * @param array<int, string> $separators
     * @param bool $isCode
     * @param \MarkupCarve\Carve\Writer\Context $c
     */
    private function joinedLines(array $parts, array $separators, bool $isCode, Context $c): string
    {
        $value = implode("\n", $parts);
        $run = str_repeat(Atom::TICK, strspn($this->w->text->codeSpan($value), Atom::TICK));
        $closing = (str_ends_with($value, Atom::TICK) ? ' ' : '') . $run;
        $last = count($separators) - 1;
        $line = '';
        $isLastLine = true;
        // A line that grows with every join is read again each time, so the bytes read are bounded by the value.
        $budget = 16 * strlen($value) + 4096;
        for ($at = $last; $at >= 0 && $budget > 0; $at--) {
            $isJoined = $at < $last && $separators[$at + 1] === ' ';
            $isLastLine = $at === $last || ($isJoined && $isLastLine);
            $line = $parts[$at + 1] . ($isJoined ? ' ' . $line : '');
            $budget -= strlen($line);
            // Only the last line holds the closing run, and a row that ends in it is no row.
            $behind = $isCode ? ($isLastLine ? $closing : '') : $run;
            if (
                $this->mayRecheckSpanBreak($separators[$at], $parts[$at], $parts[$at + 1], $run)
                && !$this->opensInSpan($line . $behind, $c)
            ) {
                $separators[$at] = "\n";
            }
        }

        $spelling = $parts[0];
        foreach ($separators as $at => $separator) {
            $spelling .= $separator . $parts[$at + 1];
        }

        return $isCode ? $this->withoutOpeners($spelling, $value, $closing, $c) : $spelling;
    }

    /**
     * `$joined`, or `$value` with fewer line feeds where a joined line opens a block.
     */
    private function withoutOpeners(string $joined, string $value, string $closing, Context $c): string
    {
        $first = (int)strpos($value, "\n") + 1;
        $last = (int)strrpos($value, "\n");
        $candidates = [
            $joined,
            substr($value, 0, $first) . str_replace("\n", ' ', substr($value, $first)),
            str_replace("\n", ' ', substr($value, 0, $last)) . substr($value, $last),
        ];
        foreach ($candidates as $candidate) {
            if (!$this->holdsOpener($candidate . $closing, $c)) {
                return $candidate;
            }
        }

        return str_replace("\n", ' ', $value);
    }

    private function holdsOpener(string $spelling, Context $c): bool
    {
        foreach (array_slice(explode("\n", $spelling), 1) as $line) {
            if ($this->mayInterruptOrdered($line, $c) || $this->opensInSpan($line, $c)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `opensBlock()` also takes star runs with a gap, which are no thematic break.
     */
    private function opensInSpan(string $line, Context $c): bool
    {
        $shape = trim($line, " \t");
        if (preg_match('/^\*\*[* \t]*$/D', $shape) === 1) {
            return LineShapes::isThematic($shape, 0, strlen($shape));
        }

        return $this->w->text->opensBlock($line, $c);
    }

    private function isInterruptingOrderedMarkerLine(string $line): bool
    {
        $markerLine = ltrim($line, " \t");
        if ($markerLine === '') {
            return false;
        }
        $marker = Markers::read($markerLine, 0, strlen($markerLine));

        return $marker?->ordered === true && ($marker->value === 1 || $marker->value === -1);
    }

    private function mayInterruptOrdered(string $line, Context $c): bool
    {
        return ($c->owner === 'body' || $c->owner === 'description')
            && $c->blockDepth + $c->untrackedDepth + 2 <= Tables::BLOCK_DEPTH
            && $this->isInterruptingOrderedMarkerLine($line);
    }

    private function mayRecheckSpanBreak(string $separator, string $before, string $after, string $run): bool
    {
        return $separator === ' '
            && preg_match('/[ \t\r]$/', $before) !== 1
            && !str_starts_with(ltrim($after, " \t"), Shape::LINE_COMMENT)
            && preg_match('/^[ \t]{4}/', $after) !== 1
            && !$this->isInterruptingOrderedMarkerLine($after . $run)
            && preg_match('/^[ \t]*[' . Shape::BULLET_CLASS . '][ \t]+/', $after) !== 1;
    }

    private function spellableFinalSpanLine(string $line, Context $c): bool
    {
        // C2-W-151: spaces and tabs that end the line after the span are dropped from the text, not lost by the span.
        if (str_starts_with($line, ' ')) {
            return false;
        }
        if (!$c->lineAfterSpanEnds && str_starts_with(ltrim($line, " \t"), Shape::PIPE)) {
            return false;
        }
        $emittedLine = $line . $c->lineAfterSpan;
        if (!$this->w->text->opensBlock($emittedLine, $c)) {
            return true;
        }
        $pipe = $c->lineAfterSpanPipeSource;
        if (
            $pipe < 0 || $this->w->text->opensBlock($line . substr($c->lineAfterSpan, 0, $pipe) . '\\'
                . substr($c->lineAfterSpan, $pipe), $c)
        ) {
            return false;
        }
        $c->escapeFollowingPipeAt = $c->lineAfterSpanPipeText;

        return true;
    }

    /**
     * C2-W-117: a tag or mention name that the following text lengthens takes that text's leading characters, so the
     * text's value has no spelling either. A text the name takes whole is reported at its owner by the read-back.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Ast\NodeType|null $type
     * @param string $path
     * @param int $at
     * @param mixed $following The node after the tag or mention.
     *
     * @return void
     */
    private function loseLengtheningText(Node $node, ?NodeType $type, string $path, int $at, mixed $following): void
    {
        $field = match ($type) {
            NodeType::Tag => 'name',
            NodeType::Mention => 'target',
            default => null,
        };
        if (
            $field === null || !$following instanceof Node
            || !$following instanceof ReadonlyText
        ) {
            return;
        }
        if (!$this->w->lostAt($path . '/' . $at . '/' . $field)) {
            return;
        }
        $whole = $this->read->str($node, $field) . $this->read->value($following);
        if ($whole === '' || self::nameEnd($whole) !== strlen($whole)) {
            $this->w->lose($path . '/' . ($at + 1), 'text', 'value');
        }
    }

    /**
     * C2-I-092: end of a tag or mention after joining its name to the following text.
     */
    private static function nameEnd(string $text): int
    {
        $length = strlen($text);
        $end = 0;
        while (($run = strspn($text, Tables::SIGIL_MENTION_CHARS, $end)) > 0) {
            $end += $run;
            if (
                $end + 1 >= $length || $text[$end] !== Atom::JOINER
                || !str_contains(Tables::SIGIL_MENTION_CHARS, $text[$end + 1])
            ) {
                break;
            }
            $end++;
        }
        while ($end > 0 && str_contains(Atom::NAME_TRIM, $text[$end - 1])) {
            $end--;
        }

        return $end;
    }

    /**
     * C2-I-090: a sigil after a letter or number starts no form, so the node reads back as text. C2-I-092: a letter or
     * digit behind a mention or a tag lengthens its name, and no backslash keeps it out (C2-W-125 case six).
     *
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param string $path
     * @param int $next
     * @param string $out
     *
     * @return string
     */
    private function sigil(NodeType $type, string $path, int $next, string $out): string
    {
        if (Chars::isWord($this->visibleLast)) {
            $this->w->lose($path, $type->value, null);
        } elseif ($type !== NodeType::Symbol && $next >= 0 && $next < 0x80 && Chars::isWord($next)) {
            $this->w->lose($path, $type->value, $type === NodeType::Tag ? 'name' : 'target');
        } elseif ($type !== NodeType::Symbol && Text::endsNoName($next)) {
            // C2-W-117: no backslash keeps a letter, number or mark outside ASCII from the name.
            $this->w->lose($path, $type->value, null);
        }

        return $out;
    }

    /**
     * The kind the straight quote `$source` reads as behind `$before` (C2-I-104, C2-I-105).
     */
    private function quoteKind(string $source, int $before): string
    {
        $opens = QuoteRule::opens($before, $this->quoteNext);
        $next = $this->visibleNext;

        return match (true) {
            $source === Tables::SMART_SOURCES['left_double_quote'] => $opens ? 'left_double_quote' : 'right_double_quote',
            ($next >= 0x30 && $next <= 0x39) || (Chars::isWord($before) && $this->textNext && Chars::isWord($next)) => 'apostrophe',
            default => $opens ? 'left_single_quote' : 'right_single_quote',
        };
    }
}
