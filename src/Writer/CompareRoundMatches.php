<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Writer\Check\Compare;

/**
 * A cohesive part of the compare round.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait CompareRoundMatches
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $have
     * @param int $aj
     * @param string|null $last
     * @param int $vi
     * @param int $j
     * @param int $i
     * @param \MarkupCarve\Carve\Ast\NodeType|null $owner
     * @param string $path
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $want The expected siblings.
     */
    private function matchText(
        Node $node,
        array $have,
        string $path,
        ?NodeType $owner,
        int &$i,
        int &$j,
        int &$vi,
        int &$aj,
        ?string $last = null,
        array $want = [],
    ): bool {
        $value = $this->read->value($node);
        $other = $have[$j] ?? null;
        if ($other === null) {
            $mark = $this->cut ? '' : self::closer($owner);
            if ($mark !== '') {
                $at = strpos($value, $mark, $vi);
                if ($at !== false) {
                    $this->ask($path, $at);
                    $this->cut = isset($this->asks[$path][$at]);
                }
            }

            return false;
        }
        if ($this->cut) {
            return false;
        }
        if (!$other instanceof ReadonlyText) {
            return $this->matchConstruct($value, $other, $path, $i, $j, $vi, $last !== null ? $owner : null);
        }

        $textNext = ($want[$i + 1] ?? null) instanceof ReadonlyText;

        return $this->matchPlain($value, $other, $path, $i, $j, $vi, $aj, $last, $owner, $textNext);
    }

    /**
     * @param string $value
     * @param \MarkupCarve\Carve\Ast\Node $other
     * @param string $path
     * @param int $i
     * @param int $j
     * @param int $vi
     * @param \MarkupCarve\Carve\Ast\NodeType|null $owner The type of the node whose content ends with this text, or null.
     */
    private function matchConstruct(
        string $value,
        Node $other,
        string $path,
        int &$i,
        int &$j,
        int &$vi,
        ?NodeType $owner = null,
    ): bool {
        $at = $vi;
        if (($value[$at] ?? '') === Marks::LBRACE && $other instanceof SmartPunctuation) {
            $at += 2;
        }
        $this->askOpener($value, $other, $path, $at);
        // C2-W-125, case one: the content's last brace reads with the owner's closing mark as a braced opener, so the
        // owner reads on; that repairs the tree's own node and gives no kind (C2-W-088).
        $mark = self::closer($owner);
        if ($mark === '' || $mark === Atom::CLOSE || $at !== strlen($value) - 1 || $value[$at] !== Marks::LBRACE) {
            $this->constructOpener($value, $other, $path, $at);
        } elseif (isset($this->asks[$path][$at])) {
            $this->cut = true;
        }
        $pos = $this->read->offsets($other);
        if ($pos === null) {
            return false;
        }
        [$startOffset, $endOffset] = $pos;
        $end = $this->spelledEnd($value, $path, $vi, $endOffset - $startOffset);
        if ($end === null) {
            return false;
        }
        $vi = $end;
        $j++;
        if ($vi === strlen($value)) {
            $i++;
            $vi = 0;
        }

        return true;
    }

    /**
     * C2-W-090, C2-W-099: the opener of a construct the parse read takes the backslash on the character its kind names,
     * the bracket of `![` and `^[`, and on its first character where that one takes none (carve-js `escapeOpener`).
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Ast\Node $other
     * @param string $path
     * @param int $at
     */
    private function askOpener(string $value, Node $other, string $path, int $at): void
    {
        $type = $this->read->kind($other);
        $shifted = $at + strspn($value, " \t", $at) + match ($type) {
            NodeType::Image, NodeType::LiteralInline => 1,
            NodeType::Math => $this->read->bool($other, 'display') === true ? 2 : 1,
            NodeType::SmartPunctuation => ($value[$at] ?? '') === Atom::HYPHEN ? Position::HYPHEN_OFFSET : 0,
            default => 0,
        };
        if ($shifted !== $at && $shifted < strlen($value)) {
            $asked = $this->asked;
            $this->ask($path, $shifted);
            if ($this->asked > $asked) {
                return;
            }
        }
        $this->ask($path, $at);
    }

    /**
     * C2-W-088, C2-W-090: the opener of a construct the parse read where the tree has text is reported in its round,
     * at the character that takes the backslash (carve-js `escapeOpener`). A note opener and a smart quote are left
     * to the later rounds, as before.
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Ast\Node $other
     * @param string $path
     * @param int $at
     */
    private function constructOpener(string $value, Node $other, string $path, int $at): void
    {
        $type = $this->read->kind($other);
        if ($type === NodeType::InlineFootnote || $type === NodeType::SmartPunctuation) {
            return;
        }
        $at += strspn($value, " \t", $at);
        $at += match ($type) {
            NodeType::Image, NodeType::LiteralInline => 1,
            NodeType::Math => $this->read->bool($other, 'display') === true ? 2 : 1,
            default => 0,
        };
        if (isset($value[$at]) && Text::isPunct($value[$at]) && !isset($this->escapes[$path][$at])) {
            $this->differs[$path][$at] = true;
        }
    }

    /**
     * @param string $value
     * @param \MarkupCarve\Carve\Ast\Node $other
     * @param int $aj
     * @param \MarkupCarve\Carve\Ast\NodeType|null $owner
     * @param string|null $last
     * @param int $vi
     * @param int $j
     * @param int $i
     * @param string $path
     * @param bool $textNext
     */
    private function matchPlain(
        string $value,
        Node $other,
        string $path,
        int &$i,
        int &$j,
        int &$vi,
        int &$aj,
        ?string $last = null,
        ?NodeType $owner = null,
        bool $textNext = false,
    ): bool {
        $otherValue = $this->read->value($other);
        $limit = min(strlen($value) - $vi, strlen($otherValue) - $aj);
        for ($k = 0; $k < $limit; $k++) {
            if ($value[$vi + $k] !== $otherValue[$aj + $k]) {
                $this->ask($path, $vi + $k);
                if (isset($this->asks[$path][$vi + $k])) {
                    $this->differs[$path][$vi + $k] = true;
                }

                return false;
            }
        }
        $vi += $limit;
        $aj += $limit;
        if ($aj === strlen($otherValue)) {
            $j++;
            $aj = 0;
        }
        if ($vi === strlen($value)) {
            $i++;
            $vi = 0;
            if ($aj > 0 && $last !== null) {
                $this->contentEnd($last, $owner);
            }
            if ($aj > 0 && $last === null && !$textNext) {
                // The parse holds more text where the next node was written: that node did not form, and the list is
                // compared again from where the parse and the writing meet (carve-js `afterTextNode`).
                return false;
            }
            if ($aj > 0) {
                $j++;
                $aj = 0;
            }
        }

        return $limit > 0;
    }

    /**
     * The content of the node at `path` is matched to its end and the parse holds more text: its closing mark did not
     * close. The first bare closing mark in the content takes the backslash, else the end of its last text
     * (C2-W-093, C2-W-125; carve-js `afterTextNode`).
     */
    private function contentEnd(string $path, ?NodeType $type): void
    {
        $node = $this->textAt($path);
        $mark = self::closer($type);
        if ($node === null) {
            return;
        }
        // C2-W-125, case one: a brace of the content that reads as a braced opener with the mark behind it reads on.
        // The span is the tree's own node (C2-W-088), so the backslash gives no kind, and the parse behind it asks nothing.
        if ($mark !== '' && $mark !== Atom::CLOSE && $this->askOpeningBrace($node, $path, $mark)) {
            $this->cut = true;

            return;
        }
        if ($mark !== '' && ($this->askMark($node, $path, $mark) || ($mark === Atom::CLOSE && $this->askMark($node, $path, Atom::OPEN)))) {
            return;
        }
        $last = $this->lastText($node, $path);
        if ($last === null) {
            return;
        }
        [$textPath, $value] = $last;
        $length = strlen($value);
        if ($length > 0 && str_contains('\\!^$`', $value[$length - 1]) && $this->tryAsk($textPath, $length - 1)) {
            $this->differs[$textPath][$length - 1] = true;

            return;
        }
        $brace = strrpos($value, Marks::LBRACE);
        if ($brace !== false && $this->tryAsk($textPath, $brace)) {
            $this->differs[$textPath][$brace] = true;
        }
    }

    /**
     * The last brace of the content's last text that reads as a braced opener, with its mark behind it (carve-js
     * `escapeOpeningBrace`).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $mark
     */
    private function askOpeningBrace(Node $node, string $path, string $mark): bool
    {
        $last = $this->lastText($node, $path);
        if ($last === null) {
            return false;
        }
        [$textPath, $value] = $last;
        $at = strrpos($value, Marks::LBRACE);
        while ($at !== false) {
            $next = $value[$at + 1] ?? $mark;
            if (str_contains(self::BRACED_MARKS, $next) && !isset($this->escapes[$textPath][$at])) {
                return $this->tryAsk($textPath, $at);
            }
            if ($at === 0) {
                break;
            }
            $at = strrpos($value, Marks::LBRACE, $at - strlen($value) - 1);
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $mark
     * @param string $path
     */
    private function askMark(Node $node, string $path, string $mark): bool
    {
        if ($node instanceof ReadonlyText) {
            $value = $this->read->value($node);
            for ($at = strpos($value, $mark); $at !== false; $at = strpos($value, $mark, $at + 1)) {
                if ($this->tryAsk($path, $at)) {
                    return true;
                }
            }

            return false;
        }
        foreach ($this->read->childList($node) as $index => $child) {
            if ($this->askMark($child, $path . '/children/' . $index, $mark)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array{string, string}|null
     */
    private function lastText(Node $node, string $path): ?array
    {
        if ($node instanceof ReadonlyText) {
            return [$path, $this->read->value($node)];
        }
        foreach (array_reverse($this->read->childList($node), true) as $index => $child) {
            $last = $this->lastText($child, $path . '/children/' . $index);
            if ($last !== null) {
                return $last;
            }
        }

        return null;
    }

    private function tryAsk(string $path, int $offset): bool
    {
        if (isset($this->asks[$path][$offset]) || isset($this->escapes[$path][$offset])) {
            return false;
        }
        $this->ask($path, $offset);

        return isset($this->asks[$path][$offset]);
    }

    private function ask(string $path, int $offset): void
    {
        $value = $this->read->value($this->textAt($path));
        if (
            isset($value[$offset]) && Text::isPunct($value[$offset]) && !self::doubled($value, $offset)
            && !isset($this->escapes[$path][$offset]) && !isset($this->asks[$path][$offset])
        ) {
            $this->asks[$path][$offset] = true;
            $this->asked++;
        }
    }

    /**
     * C2-W-097: a literal backslash the bare write doubles, before punctuation, a space, a line end or the markup of the
     * next node; a backslash asked for there changes nothing (carve-js `escaped`).
     */
    private static function doubled(string $value, int $at): bool
    {
        if ($value[$at] !== Atom::ESCAPE) {
            return false;
        }
        $next = $value[$at + 1] ?? '';

        return $next === '' || $next === ' ' || $next === "\n" || Text::isPunct($next);
    }

    /**
     * Whether the node at `$path` stands in a table cell.
     */
    private function inCell(string $path): bool
    {
        $node = $this->root;
        foreach (explode('/', trim($path, '/')) as $part) {
            $node = $this->read->step($node, $part);
            if ($node === null) {
                return false;
            }
            if ($node instanceof Node && $node instanceof TableCell) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    private function textAt(string $path): ?Node
    {
        $node = $this->root;
        foreach (explode('/', trim($path, '/')) as $part) {
            $node = $this->read->step($node, $part);
            if ($node === null) {
                return null;
            }
        }

        return $node instanceof Node ? $node : null;
    }

    /**
     * Where the text at `$from` ends after `$bytes` of its written form: the bare write doubles a backslash before
     * punctuation or a space (C2-W-097) and escapes a pipe in a cell (C2-W-098), as carve-js `spelledEnd` counts.
     */
    private function spelledEnd(string $value, string $path, int $from, int $bytes): ?int
    {
        $at = $from;
        $length = strlen($value);
        $cell = null;
        while ($bytes > 0 && $at < $length) {
            $char = $value[$at];
            $always = $char === Atom::ESCAPE
                ? $at + 1 < $length && ($value[$at + 1] === ' ' || $value[$at + 1] === "\n" || Text::isPunct($value[$at + 1]))
                : $char === Shape::PIPE && ($cell ??= $this->inCell($path));
            $bytes -= 1 + (isset($this->escapes[$path][$at]) || $always ? 1 : 0);
            $at++;
        }

        return $bytes === 0 ? $at : null;
    }

    /**
     * Whether the parsed node spans other bytes than the written spelling of the expected node at `$path`, on one line.
     *
     * @param string $path
     * @param \MarkupCarve\Carve\Ast\Node $other
     */
    private function extentDiffers(string $path, Node $other): bool
    {
        $packed = RepairTrace::packPath($path);
        $start = $this->nodeStarts[$packed] ?? null;
        $end = $this->nodeEnds[$packed] ?? null;
        $pos = $this->read->offsets($other);
        if ($start === null || $end === null || $pos === null || $this->source === null) {
            return false;
        }

        return !str_contains(substr($this->source, $start, $end - $start), "\n") && $pos[1] - $pos[0] !== $end - $start;
    }

    private static function closer(?NodeType $type): string
    {
        return Compare::CLOSING_MARKS[$type->value ?? ''] ?? '';
    }
}
