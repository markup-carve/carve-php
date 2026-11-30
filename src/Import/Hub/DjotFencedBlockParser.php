<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Parser\Block\FencedBlockParser;

/**
 * djot.js opens a code fence only on a single-word info string; the library also accepts the djot-php `lang [Label]`
 * form, which strict Djot reads as a code span.
 */
final class DjotFencedBlockParser extends FencedBlockParser
{
    /**
     * @return array{fence: string, char: string, length: int, info: string, indent: string}|null
     */
    public function parseCodeFenceOpener(string $line): ?array
    {
        $opener = parent::parseCodeFenceOpener($line);
        if ($opener !== null && preg_match('/\s/', $opener['info']) === 1) {
            return null;
        }

        return $opener;
    }
}
