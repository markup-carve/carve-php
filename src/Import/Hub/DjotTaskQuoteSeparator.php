<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Distinguish a quote continuation from separate quote paragraphs.
 *
 * @internal
 */
final class DjotTaskQuoteSeparator
{
    /**
     * @param array<string> $lines
     * @param int $start
     */
    public function single(array $lines, int $start): bool
    {
        $separators = 0;
        for ($at = $start + 1, $count = count($lines); $at < $count; $at++) {
            $line = $lines[$at] ?? '';
            if (trim($line) === '') {
                break;
            }
            if (preg_match('/\A[ \t]*>[ \t]*\z/', $line) === 1) {
                $separators++;
            }
        }

        return $separators === 1;
    }
}
