<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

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

    public function __construct(private DjotListParser $lists, private FencedBlockParser $fences)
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
        $moved = $this->moved($lines[$at], $indent);
        if ($moved !== null) {
            $rewrites[$at] = $moved;
        }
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
        if ($this->fence !== null) {
            $rewrites[$at] = str_repeat(' ', $this->shift) . $lines[$at];
        }
    }

    private function moved(string $line, int $indent): ?string
    {
        if ($this->column === null || $indent <= $this->indent) {
            $this->fence = null;
            $this->movedFrom = null;

            return null;
        }
        $text = ltrim($line, " \t");
        if ($this->fence !== null) {
            if ($this->fences->isCodeFenceCloser($text, $this->fence['char'], $this->fence['length'])) {
                $this->fence = null;
            }

            return str_repeat(' ', $this->shift) . $line;
        }
        if ($this->movedFrom !== null && $indent >= $this->movedFrom) {
            return str_repeat(' ', $this->shift) . $line;
        }
        if ($indent >= $this->column) {
            if ($indent === $this->column) {
                $this->sublist = $this->lists->parseListItemMarker($text) ?? $this->sublist;
            }

            return null;
        }
        $this->fence = $this->fences->parseCodeFenceOpener($text);
        $this->shift = $this->column - $indent;
        $this->movedFrom = $this->opensList($text) ? $indent : null;

        return str_repeat(' ', $this->column) . $text;
    }

    /**
     * Whether a moved line opens a list of its own rather than an item of the list open at the sublist column.
     */
    private function opensList(string $text): bool
    {
        $marker = $this->lists->parseListItemMarker($text);
        if ($marker === null || $this->sublist === null) {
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
