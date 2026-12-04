<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Parser\Block\FencedBlockParser;

/**
 * djot.js opens a code fence only on a single-word info string; the library also accepts the djot-php `lang [Label]`
 * form, which strict Djot reads as a code span. Likewise a div opener takes only a class word, not the djot-php
 * attribute block (`:::{.note}` is an attributed span in djot.js).
 */
final class DjotFencedBlockParser extends FencedBlockParser
{
    /**
     * @return array{fence: string, char: string, length: int, info: string, indent: string}|null
     */
    public function parseCodeFenceOpener(string $line): ?array
    {
        if ($this->parseRawBlockOpener($line) !== null) {
            return null;
        }
        $opener = parent::parseCodeFenceOpener($line);
        if ($opener !== null && preg_match('/\s/', $opener['info']) === 1) {
            return null;
        }

        return $opener;
    }

    /**
     * Djot accepts a raw fence at the content column of its host, including an indented top-level block.
     *
     * @return array{fence: string, length: int, format: string}|null
     */
    public function parseRawBlockOpener(string $line): ?array
    {
        return parent::parseRawBlockOpener(ltrim($line, " \t"));
    }

    /**
     * @return array{fence: string, length: int, className: string, attributes: array<string, string>}|null
     */
    public function parseDivFenceOpener(string $line): ?array
    {
        $opener = parent::parseDivFenceOpener($line);
        if ($opener !== null && preg_match('/^[ \t]*:{3,}[ \t]*\{/', $line) === 1) {
            return null;
        }

        return $opener;
    }
}
