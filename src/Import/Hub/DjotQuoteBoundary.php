<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * A quoted fence or div leaves no paragraph for an unmarked line to continue.
 *
 * @internal
 */
final class DjotQuoteBoundary
{
    public function __construct(
        private readonly DjotFencedBlockParser $fences,
        private readonly DjotListParser $lists,
    ) {
    }

    /**
     * @param array<string> $lines
     * @param int $start
     */
    public function end(array $lines, int $start): ?int
    {
        $allowsLazy = true;
        $afterItem = false;
        $paragraphOpen = false;
        $codeFence = null;
        $divFence = null;
        $count = count($lines);
        for ($at = $start; $at < $count; $at++) {
            $line = $lines[$at];
            if (preg_match('/^>(?:[ \t](.*))?$/', $line, $match) === 1) {
                $content = $match[1] ?? '';
                if ($codeFence !== null) {
                    if ($this->fences->isCodeFenceCloser($content, $codeFence['char'], $codeFence['length'])) {
                        $codeFence = null;
                    }
                    $allowsLazy = false;

                    continue;
                }
                if ($divFence !== null) {
                    if ($this->fences->isDivFenceCloser($content, $divFence)) {
                        $divFence = null;
                    }
                    $allowsLazy = false;

                    continue;
                }
                $codeFence = $afterItem ? $this->fences->parseCodeFenceOpener($content) : null;
                $divFence = $afterItem ? ($this->fences->parseDivFenceOpener($content)['length'] ?? null) : null;
                $allowsLazy = $content !== '' && $codeFence === null && $divFence === null;
                $afterItem = !$paragraphOpen && $this->lists->parseListItemMarker($content) !== null;
                $paragraphOpen = $content !== '' && !$afterItem;

                continue;
            }
            if (
                $at > $start && ($line[0] ?? '') !== ' ' && ($line[0] ?? '') !== "\t"
                && !$allowsLazy && trim($line) !== ''
            ) {
                return $at;
            }

            break;
        }

        return null;
    }

    /**
     * A blank after an unclosed fence in a quote spaces the sibling items outside that quote.
     *
     * @param array<string> $lines
     * @param int $start
     * @param int $consumed
     * @param array{content: string} $marker
     */
    public function spacesList(array $lines, int $start, int $consumed, array $marker): bool
    {
        if (preg_match('/^(?:[-+*]|[0-9]+[.)])[ \t]+#{1,6}[ \t]/', $marker['content']) !== 1) {
            return false;
        }
        $fence = null;
        $base = strspn($lines[$start], " \t");
        $ownerColumn = strlen($lines[$start]) - strlen($marker['content']);
        for ($at = $start + 1, $end = $start + $consumed; $at < $end; $at++) {
            $line = $lines[$at];
            if (preg_match('/^[ \t]*>[ \t]+(.*)$/', $line, $match) === 1) {
                $content = $match[1];
                if ($fence !== null && $this->fences->isCodeFenceCloser($content, $fence['char'], $fence['length'])) {
                    $fence = null;
                } elseif ($fence === null && strspn($line, " \t") === $ownerColumn) {
                    $fence = $this->fences->parseCodeFenceOpener($content);
                }

                continue;
            }
            if ($fence === null || trim($line) !== '') {
                continue;
            }
            $next = $at + 1;
            while ($next < $end && trim($lines[$next]) === '') {
                $next++;
            }
            $item = $next < $end ? $this->lists->parseListItemMarker(ltrim($lines[$next], " \t")) : null;
            if ($item !== null && strspn($lines[$next], " \t") === $base && $this->lists->itemMatchesList($marker, $item)) {
                return true;
            }
        }

        return false;
    }
}
