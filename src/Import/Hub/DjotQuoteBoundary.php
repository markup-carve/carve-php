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
                $afterItem = $this->lists->parseListItemMarker($content) !== null;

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
}
