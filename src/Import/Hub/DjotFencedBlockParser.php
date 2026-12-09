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
        $opener = parent::parseCodeFenceOpener($line);
        if ($opener !== null && preg_match('/\s/', $opener['info']) === 1) {
            return null;
        }

        return $opener;
    }

    /**
     * Djot accepts a raw fence at the content column of its host, including an indented top-level block, and opens
     * it with tildes as well as backticks (djot.js).
     *
     * @return array{fence: string, length: int, format: string, char: string}|null
     */
    public function parseRawBlockOpener(string $line): ?array
    {
        $line = ltrim($line, " \t");
        if (($line[0] ?? '') === '~') {
            if (preg_match('/^(~{3,})[ \t]*=(\w+)[ \t]*$/', $line, $matches) !== 1) {
                return null;
            }

            return ['fence' => $matches[1], 'length' => strlen($matches[1]), 'format' => $matches[2], 'char' => '~'];
        }
        $opener = parent::parseRawBlockOpener($line);

        return $opener === null ? null : $opener + ['char' => '`'];
    }

    /**
     * A raw block closed by a fence of its opener's own character. Every line keeps its line feed, blank lines at
     * either end included, as djot.js reads the block.
     *
     * @param array<string> $lines
     * @param int $start
     *
     * @return array{format: string, content: string, consumed: int, closed: bool}|null
     */
    public function readRawFence(array $lines, int $start): ?array
    {
        $opener = $this->parseRawBlockOpener($lines[$start]);
        if ($opener === null) {
            return null;
        }
        $content = '';
        for ($i = $start + 1, $count = count($lines); $i < $count; $i++) {
            if ($this->isCodeFenceCloser($lines[$i], $opener['char'], $opener['length'])) {
                return ['format' => $opener['format'], 'content' => $content, 'consumed' => $i + 1 - $start, 'closed' => true];
            }
            $content .= $lines[$i] . "\n";
        }

        return ['format' => $opener['format'], 'content' => $content, 'consumed' => $i - $start, 'closed' => false];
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
