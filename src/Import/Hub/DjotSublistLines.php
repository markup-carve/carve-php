<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\ListBlock;
use Djot\Parser\Block\FencedBlockParser;

/**
 * Lines between an item's column and the content column of a sublist opened on its marker line (`1. - x`).
 *
 * djot.js keeps such a line in the item, and no container below the sublist column tells it apart from a line at that
 * column. The library ends its sublist region there and drops the line from the list, so it reads it at the column.
 *
 * @internal
 */
final class DjotSublistLines
{
    /**
     * @var int|null The sublist content column of the current item; null when its marker line opens no sublist.
     */
    private ?int $column = null;

    private int $indent = 0;

    /**
     * @var array{fence: string, char: string, length: int, info: string, indent: string}|null The open moved fence.
     */
    private ?array $fence = null;

    private int $shift = 0;

    /**
     * @var array{type: string, marker: string, style?: string, alpha_style?: string}|null The marker of the list open
     *     at the sublist column.
     */
    private ?array $sublist = null;

    /**
     * @var int|null The original indent of a moved line that opens its own list; later lines at or past it are its
     *     content and shift with it. An item joining the list at the sublist column takes that column, so none shift.
     */
    private ?int $movedFrom = null;

    /**
     * @var int|null The original indent of a moved item that joined the list at the sublist column. djot.js keeps a
     *     later item marker of that list deeper than it in the item, so such a line keeps its distance to it.
     */
    private ?int $joinedFrom = null;

    private int $joinShift = 0;

    /**
     * Whether a block start at or left of the open item's column has closed the sublist.
     */
    private bool $closed = false;

    /**
     * The column a line must pass to stay in the open list: the sublist column, or the original indent of a moved item
     * that opened a list of its own.
     */
    private int $edge = 0;

    /**
     * Whether the open item of the sublist has a paragraph a lazy line continues.
     */
    private bool $lazy = false;

    /**
     * @var array{fence: string, char: string, length: int, info: string, indent: string}|null The fence open since.
     */
    private ?array $closingFence = null;

    /**
     * Whether the item's last block since then holds no paragraph a lazy line could continue.
     */
    private bool $noParagraph = false;

    /**
     * @param \MarkupCarve\Carve\Import\Hub\DjotListParser $lists
     * @param \Djot\Parser\Block\FencedBlockParser $fences
     * @param \Closure(string): bool $opensBlock Whether a line is a block start rather than lazy paragraph text.
     */
    public function __construct(private DjotListParser $lists, private FencedBlockParser $fences, private Closure $opensBlock)
    {
    }

    /**
     * Starts an item read from a list line at `$indent`; true when its marker line opens a sublist.
     *
     * @param string $line
     * @param int $indent
     * @param array{type: string, content: string} $item
     * @param bool $break Whether the item's content is a thematic break, which opens no sublist.
     */
    public function item(string $line, int $indent, array $item, bool $break): bool
    {
        $this->column = null;
        $this->indent = $indent;
        $this->fence = null;
        $this->movedFrom = null;
        $this->joinedFrom = null;
        $this->closed = false;
        $this->closingFence = null;
        $this->noParagraph = false;
        if ($break) {
            return false;
        }
        $content = $item['content'];
        // The shapes a list marker can take, before the full marker rules run.
        if (preg_match('/\A(?:[-*+]|\(?[0-9a-zA-Z]+[.)])(?:[ \t]|\z)/', $content) !== 1) {
            return false;
        }
        $inner = $this->lists->parseListItemMarker($content);
        if ($inner === null || $inner['type'] === ListBlock::TYPE_DEFINITION) {
            return false;
        }
        $this->sublist = $inner;
        $this->lazy = $inner['content'] !== '';
        $this->edge = $indent + ($item['type'] === ListBlock::TYPE_ORDERED ? strlen(ltrim($line, " \t")) - strlen($content) : 2);
        $this->column = $indent + ($item['type'] === ListBlock::TYPE_ORDERED ? strlen(ltrim($line, " \t")) - strlen($content) : 2);

        return true;
    }

    /**
     * Records the line at `$at` moved to the sublist column when it sits between the columns. A code fence opened there
     * moves with its content and closer by one shift, so its content keeps its columns relative to the fence.
     *
     * @param array<string> $lines
     * @param int $at
     * @param int $indent
     * @param array<int, string> $rewrites
     */
    public function collect(array $lines, int $at, int $indent, array &$rewrites): void
    {
        $this->follow(ltrim($lines[$at], " \t"), $indent);
        $moved = $this->moved($lines[$at], $indent);
        if ($moved !== null) {
            $rewrites[$at] = $moved;
        }
    }

    /**
     * djot.js ends the item's list at an unindented line when no paragraph is open for it to continue. The library
     * misses that once a fence or break has closed the sublist; true while that is the case.
     */
    public function leavesNoParagraph(): bool
    {
        return $this->closingFence !== null || $this->noParagraph;
    }

    private function follow(string $text, int $indent): void
    {
        if ($this->column === null || $indent <= $this->indent) {
            $this->closed = false;
            $this->closingFence = null;
            $this->noParagraph = false;

            return;
        }
        if ($this->closingFence !== null) {
            if ($this->fences->isCodeFenceCloser($text, $this->closingFence['char'], $this->closingFence['length'])) {
                $this->closingFence = null;
                $this->noParagraph = true;
            }

            return;
        }
        $break = preg_match('/\A(?:[-*][ \t]*){3,}\z/', rtrim($text, " \t")) === 1;
        $fence = $this->fences->parseCodeFenceOpener($text);
        if (!$this->closed) {
            $marker = $this->lists->parseListItemMarker($text);
            $this->closed = $indent <= $this->edge && $marker === null
                && (!$this->lazy || $break || ($this->opensBlock)($text));
            $this->lazy = $marker === null || $marker['content'] !== '';
        } elseif (!$this->noParagraph) {
            // After the sublist, a fence or break opens a block only where no paragraph is open.
            return;
        }
        $this->closingFence = $this->closed ? $fence : null;
        $this->noParagraph = $this->closed && $break;
    }

    /**
     * Records a blank line inside a moved fence, shifted with it.
     *
     * @param array<string> $lines
     * @param int $at
     * @param array<int, string> $rewrites
     */
    public function collectBlank(array $lines, int $at, array &$rewrites): void
    {
        $this->noParagraph = $this->noParagraph || ($this->closed && $this->closingFence === null);
        $this->lazy = false;
        if ($this->fence !== null) {
            $rewrites[$at] = str_repeat(' ', $this->shift) . $lines[$at];
        }
    }

    private function moved(string $line, int $indent): ?string
    {
        if ($this->column === null || $indent <= $this->indent) {
            $this->fence = null;
            $this->movedFrom = null;
            $this->joinedFrom = null;

            return null;
        }
        $text = ltrim($line, " \t");
        if ($this->fence !== null) {
            if ($this->fences->isCodeFenceCloser($text, $this->fence['char'], $this->fence['length'])) {
                $this->fence = null;
            }

            // A line left of the fence's own column loses all its indentation as code, so it goes to the new column.
            return $indent + $this->shift < (int)$this->column ? str_repeat(' ', (int)$this->column) . $text
                : str_repeat(' ', $this->shift) . $line;
        }
        if ($this->movedFrom !== null && $indent >= $this->movedFrom) {
            return str_repeat(' ', $this->shift) . $line;
        }
        $marker = $this->lists->parseListItemMarker($text);
        if ($this->inJoinedItem($indent, $marker)) {
            return str_repeat(' ', $this->joinShift) . $line;
        }
        if ($indent >= $this->column) {
            if ($indent === $this->column && $marker !== null) {
                $this->sublist = $marker;
                $this->joinedFrom = null;
                $this->edge = $indent;
            }

            return null;
        }
        $this->fence = $this->fences->parseCodeFenceOpener($text);
        $this->shift = $this->column - $indent;
        $opens = $marker !== null && $this->opensList($marker);
        $this->movedFrom = $opens ? $indent : null;
        if ($marker !== null) {
            $this->joinedFrom = $opens ? null : $indent;
            $this->edge = $opens ? $indent : (int)$this->column;
            $this->joinShift = $this->shift;
        }

        return str_repeat(' ', $this->column) . $text;
    }

    /**
     * Whether an item marker of the sublist's list at `$indent` stays in the moved item that joined that list.
     *
     * @param int $indent
     * @param array{type: string, marker: string, style?: string, alpha_style?: string}|null $marker
     */
    private function inJoinedItem(int $indent, ?array $marker): bool
    {
        return $this->joinedFrom !== null && $marker !== null && $indent > $this->joinedFrom && $indent <= (int)$this->column
            && !$this->opensList($marker);
    }

    /**
     * Whether a moved line opens a list of its own rather than an item of the list open at the sublist column.
     *
     * @param array{type: string, marker: string, style?: string, alpha_style?: string} $marker
     */
    private function opensList(array $marker): bool
    {
        if ($this->sublist === null) {
            return false;
        }

        if ($marker['type'] !== $this->sublist['type'] || $marker['marker'] !== $this->sublist['marker']) {
            return true;
        }
        // An ambiguous `i.` joins an alphabetic list as well as a roman one.
        $style = $marker['style'] ?? null;
        $alpha = $marker['alpha_style'] ?? $style;

        return $style !== ($this->sublist['style'] ?? null)
            && $alpha !== ($this->sublist['alpha_style'] ?? $this->sublist['style'] ?? null);
    }
}
