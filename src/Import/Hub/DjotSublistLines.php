<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\ListBlock;
use Djot\Parser\Block\FencedBlockParser;

/**
 * Lines between an item's column and the content column of a sublist opened on its marker line (`1. - x`), or the
 * item's own content column when it opens none.
 *
 * djot.js keeps such a line in the item, and no container below the sublist column tells it apart from a line at that
 * column. The library ends its sublist region there and drops the line from the list, so it reads it at the column.
 *
 * @internal
 */
final class DjotSublistLines
{
    /**
     * @var int|null The sublist content column of the current item, or its own content column when its marker line opens
     *     no sublist; null before the first item.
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
     * Whether the last line read at the sublist's level leaves a paragraph or heading open, which djot.js extends with a
     * lazy line that opens no block.
     */
    private bool $paragraph = false;

    /**
     * Whether that paragraph is the moved or joined item's own, which every non-blank line past the item's column
     * extends.
     */
    private bool $itemParagraph = false;

    /**
     * Whether the list opened at the sublist column still continues: a line at or left of that column that is not one
     * of its items closes it, and a moved item of the same kind then opens a list of its own.
     */
    private bool $sublistOpen = false;

    /**
     * The indent of the list the moved or joined item belongs to; a line must pass it or carry a marker of that list
     * before it reaches the item.
     */
    private int $itemList = 0;

    /**
     * @var array{type: string, marker: string, style?: string, alpha_style?: string}|null The marker of that list while
     *     it is open.
     */
    private ?array $listMarker = null;

    /**
     * Whether the item opens no sublist on its marker line.
     */
    private bool $plain = false;

    /**
     * Whether the plain item's own paragraph is open.
     */
    private bool $own = false;

    private bool $afterBlank = false;

    /**
     * @var array{indent: int, marker: array{type: string, marker: string, style?: string, alpha_style?: string}}|null
     *     The list a plain item holds at or past its content column.
     */
    private ?array $deeper = null;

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
        $this->plain = false;
        $this->deeper = null;
        $this->own = false;
        $this->afterBlank = false;
        $this->indent = $indent;
        $this->fence = null;
        $this->movedFrom = null;
        $this->joinedFrom = null;
        $this->listMarker = null;
        $this->paragraph = false;
        $this->itemParagraph = false;
        $this->closed = false;
        $this->closingFence = null;
        $this->noParagraph = false;
        if ($break) {
            return $this->plainItem($line, $indent, $item);
        }
        $content = $item['content'];
        // The shapes a list marker can take, before the full marker rules run.
        if (preg_match('/\A(?:[-*+]|\(?[0-9a-zA-Z]+[.)])(?:[ \t]|\z)/', $content) !== 1) {
            return $this->plainItem($line, $indent, $item);
        }
        $inner = $this->lists->parseListItemMarker($content);
        if ($inner === null || $inner['type'] === ListBlock::TYPE_DEFINITION) {
            return $this->plainItem($line, $indent, $item);
        }
        $this->sublist = $inner;
        $this->sublistOpen = true;
        $this->paragraph = $this->opensParagraph($content);
        $this->lazy = $inner['content'] !== '';
        $this->edge = $indent + ($item['type'] === ListBlock::TYPE_ORDERED ? strlen(ltrim($line, " \t")) - strlen($content) : 2);
        $this->column = $indent + ($item['type'] === ListBlock::TYPE_ORDERED ? strlen(ltrim($line, " \t")) - strlen($content) : 2);

        return true;
    }

    /**
     * A plain item (no sublist on its marker line) moves the lines between its column and its content column the same
     * way, to its content column.
     *
     * @param string $line
     * @param int $indent
     * @param array{type: string, content: string} $item
     */
    private function plainItem(string $line, int $indent, array $item): bool
    {
        $this->sublist = null;
        $this->plain = true;
        $this->own = $this->plainText($item['content'], $this->lists->parseListItemMarker($item['content']));
        $this->sublistOpen = false;
        $this->paragraph = $this->opensParagraph($item['content']);
        $this->lazy = $item['content'] !== '';
        $this->column = $indent + ($item['type'] === ListBlock::TYPE_ORDERED ? strlen(ltrim($line, " \t")) - strlen($item['content']) : 2);
        $this->edge = $indent;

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

    public function resumeParagraph(): void
    {
        $this->closingFence = null;
        $this->noParagraph = false;
        $this->closed = true;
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
        $this->paragraph = false;
        $this->itemParagraph = false;
        $this->own = false;
        $this->afterBlank = true;
        if ($this->fence !== null) {
            $rewrites[$at] = str_repeat(' ', $this->shift) . $lines[$at];
        }
    }

    private function moved(string $line, int $indent): ?string
    {
        $text = ltrim($line, " \t");
        $continued = $this->continued($line, $text, $indent);
        if ($continued !== false) {
            return $continued;
        }
        if ($this->column === null || $indent <= $this->indent) {
            $this->fence = null;
            $this->movedFrom = null;
            $this->joinedFrom = null;
            $this->paragraph = false;
            $this->itemParagraph = false;

            return null;
        }
        if ($this->fence !== null) {
            if ($this->fences->isCodeFenceCloser($text, $this->fence['char'], $this->fence['length'])) {
                $this->fence = null;
            }

            // A line left of the fence's own column loses all its indentation as code, so it goes to the new column.
            return $indent + $this->shift < (int)$this->column ? str_repeat(' ', (int)$this->column) . $text
                : str_repeat(' ', $this->shift) . $line;
        }
        $marker = $this->lists->parseListItemMarker($text);
        if ($this->ownParagraph($text, $marker)) {
            return null;
        }
        $lazy = $this->paragraph && $marker === null && !($this->opensBlock)($text);
        $this->paragraph = $lazy || $this->opensParagraph($text);
        $this->itemParagraph = $lazy && $this->itemParagraph;
        if ($indent >= $this->column) {
            $this->trackDeeper($indent, $this->breakItem($text, $indent, $marker) ? $marker : null, $lazy);
            $this->atColumn($indent, $marker, $lazy);

            return null;
        }

        return $this->moveIn($text, $indent, $marker, $lazy);
    }

    /**
     * Moves a line between the item's column and the sublist column to the sublist column.
     *
     * @param string $text
     * @param int $indent
     * @param array{type: string, marker: string, style?: string, alpha_style?: string}|null $marker
     * @param bool $lazy Whether the line is lazy text of the open paragraph.
     */
    private function moveIn(string $text, int $indent, ?array $marker, bool $lazy): string
    {
        $column = (int)$this->column;
        if ($lazy) {
            return str_repeat(' ', $column) . $text;
        }
        $this->fence = $this->fences->parseCodeFenceOpener($text);
        $this->shift = $column - $indent;
        if ($marker === null) {
            $this->movedFrom = null;
            $this->joinedFrom = null;
            $this->listMarker = null;
            $this->sublistOpen = false;
            $this->deeper = null;

            return str_repeat(' ', $column) . $text;
        }
        $opens = $this->opensList($marker);
        if (!$this->inItemList($text)) {
            $joins = $this->sublistOpen && !$opens;
            $this->itemList = $joins ? $column : $indent;
            $this->listMarker = $joins ? $this->sublist : $marker;
        }
        if ($this->deeper !== null && $this->lists->itemMatchesList($this->deeper['marker'], $marker)) {
            $this->itemList = $this->deeper['indent'];
            $this->listMarker = $this->deeper['marker'];
        }
        $this->deeper = null;
        $this->sublistOpen = $this->sublistOpen && !$opens;
        $this->movedFrom = $opens ? $indent : null;
        $this->joinedFrom = $opens ? null : $indent;
        $this->edge = $opens ? $indent : $column;
        $this->joinShift = $this->shift;
        $this->itemParagraph = $this->paragraph;

        return str_repeat(' ', $column) . $text;
    }

    /**
     * A line at or past the sublist column stays where it is. One at the column closes the list there unless it is one
     * of its items or lazy text, and an item there ends any moved item.
     *
     * @param int $indent
     * @param array{type: string, marker: string, style?: string, alpha_style?: string}|null $marker
     * @param bool $lazy
     */
    private function atColumn(int $indent, ?array $marker, bool $lazy): void
    {
        if ($indent !== $this->column) {
            return;
        }
        $this->sublistOpen = $marker !== null || ($lazy && $this->sublistOpen);
        if ($marker === null) {
            $this->listMarker = $lazy ? $this->listMarker : null;

            return;
        }
        $this->sublist = $marker;
        $this->joinedFrom = null;
        $this->movedFrom = null;
        $this->listMarker = null;
        $this->edge = $indent;
    }

    /**
     * Whether a line is text of the plain item's own paragraph, which takes any line inside the item, list markers
     * included. A plain line after a blank opens that paragraph when no deeper list is open.
     *
     * @param string $text
     * @param array{type: string, marker: string, style?: string, alpha_style?: string}|null $marker
     */
    private function ownParagraph(string $text, ?array $marker): bool
    {
        if (!$this->plain) {
            return false;
        }
        $afterBlank = $this->afterBlank;
        $this->afterBlank = false;
        if ($this->own) {
            return true;
        }
        $this->own = $afterBlank && $this->deeper === null && $this->plainText($text, $marker);

        return false;
    }

    /**
     * @param string $text
     * @param array{type: string, marker: string, style?: string, alpha_style?: string}|null $marker
     */
    private function plainText(string $text, ?array $marker): bool
    {
        return $text !== '' && $marker === null && !str_starts_with($text, '>') && !($this->opensBlock)($text);
    }

    /**
     * Whether a marker line is an item: a line that also reads as a thematic break is one only where it continues the
     * list a plain item holds.
     *
     * @param string $text
     * @param int $indent
     * @param array{type: string, marker: string, style?: string, alpha_style?: string}|null $marker
     */
    private function breakItem(string $text, int $indent, ?array $marker): bool
    {
        if ($marker === null) {
            return false;
        }
        if (preg_match('/\A(?:[-*][ \t]*){3,}\z/', rtrim($text, " \t")) !== 1) {
            return true;
        }
        $deeper = $this->deeper;

        return $deeper !== null && $indent <= $deeper['indent'] && $this->lists->itemMatchesList($deeper['marker'], $marker);
    }

    /**
     * Follows the list a plain item holds past its content column: a moved item of that list joins it, so later lines
     * must pass that list's column to stay in the moved item.
     *
     * @param int $indent
     * @param array{type: string, marker: string, style?: string, alpha_style?: string}|null $marker
     * @param bool $lazy
     */
    private function trackDeeper(int $indent, ?array $marker, bool $lazy): void
    {
        if (!$this->plain) {
            return;
        }
        $deeper = $this->deeper;
        if ($marker !== null) {
            if ($deeper === null || ($indent <= $deeper['indent'] && !$this->lists->itemMatchesList($deeper['marker'], $marker))) {
                $this->deeper = ['indent' => $indent, 'marker' => $marker];
            }

            return;
        }
        if (!$lazy && $this->deeper !== null && $indent <= $this->deeper['indent']) {
            $this->deeper = null;
        }
    }

    /**
     * Whether a line is an item of the open list the moved or joined item belongs to.
     *
     * @param string $text
     */
    private function inItemList(string $text): bool
    {
        if ($this->listMarker === null) {
            return false;
        }
        $marker = $this->lists->parseListItemMarker($text);

        return $marker !== null && $this->lists->itemMatchesList($this->listMarker, $marker);
    }

    /**
     * The rewrite of a line that extends the open paragraph of a moved or joined item, or false when it does not. A line
     * past the item's original column shifts with it; a lazy line stays where it is and keeps the item open.
     *
     * @param string $line
     * @param string $text
     * @param int $indent
     */
    private function continued(string $line, string $text, int $indent): string|false|null
    {
        $from = $this->joinedFrom ?? $this->movedFrom;
        if ($from === null || $this->column === null || $this->fence !== null) {
            return false;
        }
        if ($indent > $from && ($indent > $this->itemList || $this->inItemList($text))) {
            if (!$this->itemParagraph) {
                $this->paragraph = $this->opensParagraph($text);
            }

            return str_repeat(' ', $this->joinedFrom !== null ? $this->joinShift : $this->shift) . $line;
        }

        return $this->itemParagraph && !($this->opensBlock)($text) ? null : false;
    }

    /**
     * Whether a line leaves a paragraph or heading open as the last block of its item, below any list markers and
     * quote prefixes it opens.
     *
     * @param string $text
     */
    private function opensParagraph(string $text): bool
    {
        while (true) {
            $marker = $this->lists->parseListItemMarker($text);
            if ($marker !== null) {
                $text = ltrim($marker['content'], " \t");
            } elseif (preg_match('/\A>(?:[ \t]|\z)/', $text) === 1) {
                $text = ltrim(substr($text, 1), " \t");
            } else {
                break;
            }
        }

        return $text !== '' && $this->fences->parseCodeFenceOpener($text) === null
            && $this->fences->parseDivFenceOpener($text) === null
            && preg_match('/\A(?:(?:[-*][ \t]*){3,}|\|.*\|[ \t]*)\z/', rtrim($text)) !== 1;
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
