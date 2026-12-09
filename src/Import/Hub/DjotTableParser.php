<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Parser\Block\TableParser;

/**
 * The library table parser with string attribute keys, and without the library's `+` continuation rows: djot.js ends a
 * table at a line that does not start with `|`, so `+ | b |` opens a list item.
 *
 * @internal
 */
final class DjotTableParser extends TableParser
{
    /**
     * @param string $line
     */
    public function isContinuationRow(string $line): bool
    {
        return false;
    }

    /**
     * @param string $line
     *
     * @return array<string, string>
     */
    public function extractRowAttributes(string $line): array
    {
        return self::named(parent::extractRowAttributes($line));
    }

    /**
     * @param string $line
     *
     * @return array<array{content: string, attributes: array<string, string>}>
     */
    public function parseTableCellsWithAttributes(string $line): array
    {
        $cells = parent::parseTableCellsWithAttributes($line);
        foreach ($cells as $index => $cell) {
            if ($cell['attributes'] !== []) {
                $cells[$index]['attributes'] = self::named($cell['attributes']);
            }
        }

        return $cells;
    }

    /**
     * @param array<string> $attributes
     *
     * @return array<string, string>
     */
    private static function named(array $attributes): array
    {
        $named = [];
        foreach ($attributes as $key => $value) {
            $named[DjotInlineParser::attributeKey($key)] = $value;
        }

        return $named;
    }
}
