<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Parser\Block\FencedBlockParser;

/**
 * djot.js opens a code fence only on a single-word info string; the library also accepts the djot-php `lang [Label]`
 * form, which strict Djot reads as a code span. Likewise a div opener takes only a class word, not the djot-php
 * attribute block (`:::{.note}` is an attributed span in djot.js).
 *
 * @internal
 */
final class DjotFencedBlockParser extends FencedBlockParser
{
    /**
     * @return array{fence: string, char: string, length: int, info: string, indent: string}|null
     */
    public function parseCodeFenceOpener(string $line): ?array
    {
        $opener = parent::parseCodeFenceOpener(rtrim($line, "\0"));
        if ($opener !== null && preg_match('/\s/', $opener['info']) === 1) {
            return null;
        }

        return $opener;
    }

    /**
     * djot.js opens a raw block with tildes as well as backticks.
     *
     * @return array{fence: string, length: int, format: string, indent: string}|null
     */
    public function parseRawBlockOpener(string $line): ?array
    {
        if (preg_match('/^([ \t]*)(`{3,}|~{3,})[ \t]*=(\w+)[ \t]*$/', $line, $matches) !== 1) {
            return null;
        }

        return ['fence' => $matches[2], 'length' => strlen($matches[2]), 'format' => $matches[3], 'indent' => $matches[1]];
    }

    public function isCommentOpener(string $line): bool
    {
        return parent::isCommentOpener(rtrim($line, "\0"));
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
