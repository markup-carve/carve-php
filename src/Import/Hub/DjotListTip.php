<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Parser\Block\FencedBlockParser;

/**
 * The open containers of a list region as the djot.js block loop keeps them, so `listEnd` can tell whether an
 * unindented line is lazy text of an open paragraph or closes the list. The library reads a code fence after a nested
 * list as part of the paragraph above it, and then keeps such a line in the list.
 *
 * @internal
 */
final class DjotListTip
{
    /**
     * @var string
     */
    private const QUOTE = '/\A>(?:[ \t]|\z)/';

    /**
     * @var string
     */
    private const NOTE = '/\A\[\^[^\]]+\]:(?=[ \t]|\z)/';

    /**
     * @var string
     */
    private const BREAK = '/\A[-*][ \t]*[-*][ \t]*[-*][-* \t]*\z/';

    /**
     * @var string
     */
    private const ROW = '/\A\|.*\|[ \t]*\z/';

    /**
     * The containers a block start can open in.
     *
     * @var array<string>
     */
    private const HOLDERS = [DjotOpenBlock::LIST, DjotOpenBlock::ITEM, DjotOpenBlock::NOTE, DjotOpenBlock::QUOTE, DjotOpenBlock::DIV];

    /**
     * @var array<int, \MarkupCarve\Carve\Import\Hub\DjotOpenBlock>
     */
    private array $open = [];

    /**
     * The open containers of the current line that it continued.
     */
    private int $matched = -1;

    private int $at = 0;

    /**
     * Whether the line read last is lazy text of an open paragraph.
     */
    private bool $lazy = false;

    /**
     * Whether a code block has ended with its container rather than at a closing fence.
     */
    private bool $endedFence = false;

    private ?DjotOpenBlock $paragraphAfterCode = null;

    /**
     * The state of the innermost attribute group in `DjotAttributeOpener`.
     */
    private string $groupState = '';

    /**
     * @param \MarkupCarve\Carve\Import\Hub\DjotListParser $lists
     * @param \Djot\Parser\Block\FencedBlockParser $fences
     * @param \Closure(string): bool $opensBlock
     */
    public function __construct(
        private DjotListParser $lists,
        private FencedBlockParser $fences,
        private Closure $opensBlock,
    ) {
    }

    public function reset(): void
    {
        $this->open = [];
        $this->paragraphAfterCode = null;
        $this->endedFence = false;
    }

    /**
     * Reads the next line of the region; false once djot.js has closed the list the region opens with.
     *
     * @param string $line
     */
    public function read(string $line): bool
    {
        $this->lazy = false;
        $line = rtrim($line, "\r\n");
        $blank = trim($line, " \t") === '';
        $this->at = 0;
        if ($this->continueOpen($line, $blank)) {
            // A closing fence ends its code block.
            $this->open = array_slice($this->open, 0, $this->matched + 1);

            return $this->listOpen();
        }
        $last = $this->open[$this->matched] ?? null;
        if ($last !== null && $last->kind === DjotOpenBlock::CODE) {
            return $this->listOpen();
        }
        $previous = end($this->open) ?: null;
        $started = !$blank && ($last === null || in_array($last->kind, self::HOLDERS, true)) && $this->openStarts($line);
        $tip = end($this->open);
        $lazy = !$blank && !$started && $this->matched < count($this->open) - 1
            && $tip !== false && ($tip->kind === DjotOpenBlock::PARAGRAPH || $tip->kind === DjotOpenBlock::HEADING);
        $this->lazy = $lazy;
        if (!$lazy) {
            $this->closeUnmatched();
        }
        $tip = end($this->open);
        $kind = $tip === false ? DjotOpenBlock::ITEM : $tip->kind;
        $text = ltrim(substr($line, $this->at), " \t");
        if ($text !== '' && $kind !== DjotOpenBlock::LIST && in_array($kind, self::HOLDERS, true)) {
            if (!$this->openGroup($text, strlen($line) - strlen($text))) {
                $this->openParagraph($text, $started ? null : $previous);
            }
        }

        return $this->listOpen();
    }

    /**
     * The first line outside a note or definition list that the library would take as lazy text below an attribute group,
     * or null. djot.js reads the group as a block of its own, also while it is open.
     *
     * @param array<string> $lines
     * @param int $start
     * @param string $continues The first characters of a line that goes on with the container.
     */
    public function groupEnd(array $lines, int $start, string $continues): ?int
    {
        $this->reset();
        $count = count($lines);
        for ($at = $start; $at < $count; $at++) {
            $line = $lines[$at];
            if ($at > $start && trim($line) !== '' && !str_contains($continues, $line[0])) {
                return (end($this->open) ?: null)?->kind === DjotOpenBlock::GROUP ? $at : null;
            }
            $this->read($line);
        }

        return null;
    }

    private function openGroup(string $text, int $column): bool
    {
        if (!str_starts_with($text, '{')) {
            return false;
        }
        [$this->groupState, $end] = DjotAttributeOpener::advance('scan', $text . "\n", 1);
        if ($this->groupState === 'fail' || $this->groupState === 'done' && trim(substr($text, $end + 1)) !== '') {
            return false;
        }
        $this->open[] = new DjotOpenBlock(DjotOpenBlock::GROUP, $column);

        return true;
    }

    /**
     * A line that is not indented past the brace, or that breaks the group, makes a paragraph of it.
     */
    private function continuesGroup(int $index, string $rest, bool $blank): bool
    {
        if ($blank || $this->groupState === 'done') {
            return false;
        }
        if ($this->at > $this->open[$index]->indent) {
            [$this->groupState] = DjotAttributeOpener::advance($this->groupState, $rest . "\n", 0);
        } else {
            $this->groupState = 'fail';
        }
        if ($this->groupState === 'fail') {
            $this->open[$index] = new DjotOpenBlock(DjotOpenBlock::PARAGRAPH);
        }

        return true;
    }

    private function openParagraph(string $text, ?DjotOpenBlock $previous): void
    {
        $paragraph = new DjotOpenBlock(DjotOpenBlock::PARAGRAPH);
        $this->open[] = $paragraph;
        // Attributes and definitions can occupy the same position without starting paragraph text.
        if ($previous?->kind === DjotOpenBlock::CODE && $this->isParagraphText($text)) {
            $this->paragraphAfterCode = $paragraph;
        }
    }

    private function isParagraphText(string $text): bool
    {
        return !($this->opensBlock)($text)
            && preg_match(DjotBlockParser::REFERENCE_DEFINITION, $text) !== 1
            && preg_match('/\A\{[ \t]*%[^%]*\z/', $text) !== 1
            && !DjotAttributeOpener::opens($text) && !DjotAttributeOpener::closes([$text]);
    }

    /**
     * A paragraph opened as the code container ended owns later fence-looking lines as inline text.
     */
    public function continuesParagraphAfterCode(string $text): bool
    {
        return $this->lazy && end($this->open) === $this->paragraphAfterCode && $this->isParagraphText($text);
    }

    /**
     * Whether the line read last is lazy text after a code block ended with its container. The library still reads
     * that fence as open and leaves such a line out of the list.
     */
    public function lazyAfterEndedFence(): bool
    {
        return $this->lazy && $this->endedFence;
    }

    private function closeUnmatched(): void
    {
        $closed = array_slice($this->open, $this->matched + 1);
        foreach ($closed as $block) {
            if ($block->kind === DjotOpenBlock::CODE) {
                $this->endedFence = true;
            }
        }
        $this->open = array_slice($this->open, 0, $this->matched + 1);
    }

    private function listOpen(): bool
    {
        return ($this->open[0] ?? null)?->kind === DjotOpenBlock::LIST;
    }

    /**
     * Matches the line against the open containers, leaving `matched` at the last one it continues. True when a fence
     * closer has finished the line.
     *
     * @param string $line
     * @param bool $blank
     */
    private function continueOpen(string $line, bool $blank): bool
    {
        $this->matched = -1;
        foreach ($this->open as $index => $block) {
            $this->at += strspn($line, " \t", $this->at);
            $rest = substr($line, $this->at);
            if ($block->fence !== null && $this->closes($block->fence, $rest)) {
                return true;
            }
            $continues = $block->kind === DjotOpenBlock::GROUP
                ? $this->continuesGroup($index, $rest, $blank) : $this->continues($block, $rest, $blank);
            if (!$continues) {
                return false;
            }
            $this->matched = $index;
            if ($block->kind === DjotOpenBlock::QUOTE) {
                $this->at++;
            }
            if ($block->kind === DjotOpenBlock::CODE) {
                return false;
            }
        }

        return false;
    }

    /**
     * @param array{char: string, length: int} $fence
     * @param string $rest
     */
    private function closes(array $fence, string $rest): bool
    {
        $run = strspn($rest, $fence['char']);

        return $run >= $fence['length'] && trim(substr($rest, $run), " \t") === '';
    }

    /**
     * @param \MarkupCarve\Carve\Import\Hub\DjotOpenBlock $block
     * @param string $rest
     * @param bool $blank
     */
    private function continues(DjotOpenBlock $block, string $rest, bool $blank): bool
    {
        return match ($block->kind) {
            DjotOpenBlock::LIST => $blank || $this->at > $block->indent || $this->sameList($block, $rest),
            DjotOpenBlock::ITEM, DjotOpenBlock::NOTE => $blank || $this->at > $block->indent,
            DjotOpenBlock::QUOTE => preg_match(self::QUOTE, $rest) === 1,
            DjotOpenBlock::TABLE => preg_match(self::ROW, $rest) === 1,
            DjotOpenBlock::PARAGRAPH => !$blank,
            DjotOpenBlock::HEADING => preg_match('/\A(#+)(?:[ \t]|\z)/', $rest, $bangs) === 1
                && strlen($bangs[1]) === $block->indent,
            default => true,
        };
    }

    /**
     * @param \MarkupCarve\Carve\Import\Hub\DjotOpenBlock $block
     * @param string $rest
     */
    private function sameList(DjotOpenBlock $block, string $rest): bool
    {
        $marker = $this->lists->parseListItemMarker($rest);

        return $marker !== null && $block->marker !== null && $this->lists->itemMatchesList($block->marker, $marker);
    }

    /**
     * Opens the containers the line starts below the last one it continued, as djot.js tries its block starts; true
     * when it opened any.
     *
     * @param string $line
     */
    private function openStarts(string $line): bool
    {
        $started = false;
        while (true) {
            $this->at += strspn($line, " \t", $this->at);
            $rest = substr($line, $this->at);
            $block = $this->start($rest);
            if ($block === null) {
                return $started;
            }
            $started = true;
            $this->closeUnmatched();
            if ($block->kind === DjotOpenBlock::BREAK) {
                $this->at = strlen($line);

                return true;
            }
            $this->open[] = $block;
            $this->matched = count($this->open) - 1;
            if (!$this->advance($block, $rest)) {
                $this->at = strlen($line);

                return true;
            }
        }
    }

    /**
     * Moves past the opener of a container that holds blocks; false when the container takes the rest of the line.
     *
     * @param \MarkupCarve\Carve\Import\Hub\DjotOpenBlock $block
     * @param string $rest
     */
    private function advance(DjotOpenBlock $block, string $rest): bool
    {
        if ($block->kind === DjotOpenBlock::QUOTE) {
            $this->at++;

            return true;
        }
        if ($block->kind === DjotOpenBlock::NOTE) {
            $this->at += (int)strpos($rest, ']:') + 2;

            return true;
        }
        if ($block->kind !== DjotOpenBlock::ITEM) {
            return false;
        }
        $marker = $this->lists->parseListItemMarker($rest);
        $this->at += strlen($rest) - strlen((string)($marker['content'] ?? ''));

        return true;
    }

    /**
     * The container a line opens at `$rest` below the last matched one, or null.
     *
     * @param string $rest
     */
    private function start(string $rest): ?DjotOpenBlock
    {
        $last = $this->open[$this->matched] ?? null;
        $marker = $this->lists->parseListItemMarker($rest);
        if ($last !== null && $last->kind === DjotOpenBlock::LIST) {
            return $marker === null ? null : new DjotOpenBlock(DjotOpenBlock::ITEM, $this->at);
        }
        if ($rest === '') {
            return null;
        }
        if (preg_match(self::QUOTE, $rest) === 1) {
            return new DjotOpenBlock(DjotOpenBlock::QUOTE);
        }
        if (preg_match(self::NOTE, $rest) === 1) {
            return new DjotOpenBlock(DjotOpenBlock::NOTE, $this->at);
        }
        if (preg_match('/\A(#+)(?:[ \t]|\z)/', $rest, $bangs) === 1) {
            return new DjotOpenBlock(DjotOpenBlock::HEADING, strlen($bangs[1]));
        }
        if (preg_match(self::BREAK, rtrim($rest)) === 1) {
            return new DjotOpenBlock(DjotOpenBlock::BREAK);
        }
        if ($marker !== null) {
            $this->closeUnmatched();
            $this->open[] = new DjotOpenBlock(DjotOpenBlock::LIST, $this->at, $marker);
            $this->matched++;

            return new DjotOpenBlock(DjotOpenBlock::ITEM, $this->at);
        }

        return $this->fencedStart($rest);
    }

    /**
     * @param string $rest
     */
    private function fencedStart(string $rest): ?DjotOpenBlock
    {
        if (preg_match(self::ROW, $rest) === 1) {
            return new DjotOpenBlock(DjotOpenBlock::TABLE);
        }
        $div = $this->fences->parseDivFenceOpener($rest);
        if ($div !== null) {
            return new DjotOpenBlock(DjotOpenBlock::DIV, fence: ['char' => ':', 'length' => $div['length']]);
        }
        $code = $this->fences->parseCodeFenceOpener($rest);

        return $code === null ? null
            : new DjotOpenBlock(DjotOpenBlock::CODE, fence: ['char' => $code['char'], 'length' => $code['length']]);
    }
}
