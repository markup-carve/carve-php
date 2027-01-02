<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Export\ExportText;
use MarkupCarve\Carve\Resolve\UnicodeCase;

/**
 * C2-N-098: the note labels of the Markdown export that GFM does not read as a label of their own.
 *
 * @internal
 */
final class TypedGfmNoteLabels
{
    /**
     * @var int
     */
    private const LONGEST_LABEL = 999;

    /**
     * An ASCII label that GFM reads, the common case.
     *
     * @var string
     */
    private const PLAIN = '/^[!-%\'-;=?-Z^_a-z{-~]{1,999}$/D';

    /**
     * What GitHub or CommonMark does not read inside a footnote label.
     *
     * @var string
     */
    private const UNREADABLE = '/[ \t\r\n`&<>[\]\\\\\x{7F}-\x{9F}]/u';

    /**
     * The label written for each label that does not stay.
     *
     * @var array<string>
     */
    public readonly array $replaced;

    /**
     * @param array<string> $labels In the order in which the notes take their labels.
     */
    public function __construct(array $labels)
    {
        $kept = [];
        // What stands between `note` and `_1` in the kept labels: nothing or a number.
        $used = [];
        $others = [];
        foreach ($labels as $label) {
            $plain = preg_match(self::PLAIN, $label) === 1;
            $folded = $plain ? strtoupper($label) : (new UnicodeCase())->key($label);
            if (isset($kept[$folded]) || (!$plain && !$this->isReadable($label))) {
                $others[] = $label;

                continue;
            }
            $kept[$folded] = true;
            if (str_starts_with($folded, 'NOTE') && preg_match('/^NOTE(\d*)_\d/', $folded, $match) === 1) {
                $used[$match[1]] = true;
            }
        }
        // No kept label starts like a generated one, so none equals it or the id `note_1-2` GFM gives its second reference.
        $series = '';
        for ($next = 2; isset($used[$series]); $next++) {
            $series = (string)$next;
        }
        $replaced = [];
        foreach ($others as $at => $label) {
            $replaced[$label] = 'note' . $series . '_' . ($at + 1);
        }
        $this->replaced = $replaced;
    }

    /**
     * Whether GFM reads the label, and the export writes all of it.
     */
    private function isReadable(string $label): bool
    {
        return $label !== ''
            && mb_strlen($label, 'UTF-8') <= self::LONGEST_LABEL
            && preg_match(self::UNREADABLE, $label) !== 1
            && ExportText::stripBidi($label) === $label;
    }
}
