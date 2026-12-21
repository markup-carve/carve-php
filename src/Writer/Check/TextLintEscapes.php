<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Lint\Linter;

/**
 * C2-W-146. The lint ranges refer to the current spelling, including the blank line before a later group.
 *
 * @internal
 */
final readonly class TextLintEscapes
{
    /**
     * Necessary source marks only. The lint model decides the owner, masking and actual finding.
     */
    public function possible(string $source): bool
    {
        return preg_match(
            '%</?[a-zA-Z][a-zA-Z0-9_:-]*+(?:/?>|\s)|[*/_~=]\{|\{[.#_a-zA-Z]|~~~|:::\S'
            . '|\*[a-zA-Z0-9_][^*\n\x60{<!\\\\\x25]*+(?:$|[^*])'
            . '|(?:^|[\s(\[{])/[a-zA-Z0-9_][^/\n\x60{<!\\\\\x25]*+(?:$|[^/])'
            . '|\|[^|\n]++$|\\\\\|$%m',
            $source,
        ) !== 0;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param bool $first
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $asked
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function together(WriterState $w, bool $first, array $group, array $asked): array
    {
        $tree = $w->parsed?->readonly();
        $writer = $w->groupWriter;
        if (!$tree instanceof Document || !$writer instanceof TreeGroupWriter) {
            return $asked;
        }
        $source = implode("\n", $w->lines) . "\n";
        $prefix = $first ? '' : "\n";
        $places = [];
        foreach ((new Linter())->writerFindings($prefix . $source, $tree) as $entry) {
            if ($entry->range !== null) {
                $places[$entry->range->startOffset - strlen($prefix)] = true;
            }
        }
        if ($places === []) {
            return $asked;
        }
        $seen = [];
        foreach ($asked as $escape) {
            $seen[spl_object_id($escape->node)][$escape->at] = true;
        }
        foreach ($writer->textEscapes($w, $group, $source, $places) as $escape) {
            if (!isset($seen[spl_object_id($escape->node)][$escape->at])) {
                $asked[] = $escape;
            }
        }

        return $asked;
    }
}
