<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\UnicodeTables;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Inline\Chars;

/**
 * Internal engine type.
 *
 * @internal
 */
final class PlanSigil
{
    /**
     * @var int
     */
    public const NO_NAME = 0;

    /**
     * @var int
     */
    public const NAME = 1;

    /**
     * @var int
     */
    public const UNKNOWN = 2;

    public function __construct(private readonly PlanLeaf $leaf)
    {
    }

    private function code(int $at): int
    {
        return $this->leaf->codes[$at] ?? -1;
    }

    private static function nameCharacter(int $code): bool
    {
        return PlanCharacterClasses::contains($code, Tables::SIGIL_MENTION_CHARS);
    }

    private static function asciiLetter(int $code): bool
    {
        return ($code >= 65 && $code <= 90) || ($code >= 97 && $code <= 122);
    }

    private function innerDot(int $at, int $start): bool
    {
        return $this->code($at) === Atom::JOINER_CODE && $at !== $start && $this->code($at - 1) !== Atom::JOINER_CODE
            && self::nameCharacter($this->code($at + 1));
    }

    private function beforeWordCharacter(int $start): bool
    {
        $end = $start;
        while (
            ($this->leaf->kinds[$end] ?? null) === PlanLeaf::TEXT
            && (self::nameCharacter($this->code($end)) || $this->code($end) === Atom::JOINER_CODE)
        ) {
            $end++;
        }
        if (($this->leaf->kinds[$end] ?? null) !== PlanLeaf::TEXT) {
            return false;
        }
        $high = $this->code($end);
        if ($high < 128) {
            return false;
        }
        $low = $this->code($end + 1);
        $code = $high >= 0xD800 && $high <= 0xDBFF && $low >= 0xDC00 && $low <= 0xDFFF
            && ($this->leaf->kinds[$end + 1] ?? null) === PlanLeaf::TEXT
            ? ($high - 0xD800) * 0x400 + ($low - 0xDC00) + 0x10000 : $high;

        return Chars::isWord($code) || Chars::inRanges($code, UnicodeTables::UNICODE_MARK_RANGES);
    }

    public function sigilName(int $at): int
    {
        $start = $at + 1;
        if ($this->beforeWordCharacter($start)) {
            return self::NO_NAME;
        }
        $end = $start;
        $letters = false;
        for ($count = count($this->leaf->codes); $end < $count; $end++) {
            $value = $this->leaf->codes[$end];
            if ($this->leaf->kinds[$end] !== PlanLeaf::TEXT) {
                if (self::nameCharacter($value) || $value === Atom::JOINER_CODE) {
                    return self::UNKNOWN;
                }

                break;
            }
            if (self::nameCharacter($value)) {
                $letters = $letters || self::asciiLetter($value);
            } elseif (!$this->innerDot($end, $start)) {
                break;
            }
        }
        while ($end > $start && PlanCharacterClasses::contains($this->code($end - 1), Atom::NAME_TRIM)) {
            $end--;
        }

        return $end > $start && $letters ? self::NAME : self::NO_NAME;
    }

    private function textRunEnd(int $at, string $characters): int
    {
        $end = $at;
        while (PlanCharacterClasses::contains($this->code($end), $characters)) {
            if (($this->leaf->kinds[$end] ?? null) !== PlanLeaf::TEXT) {
                return -1;
            }
            $end++;
        }

        return $end;
    }

    public function colonName(int $at): int
    {
        $first = $this->code($at + 1);
        if (PlanCharacterClasses::contains($first, Tables::SIGIL_INLINE_EXTENSION_FIRST)) {
            $end = $this->textRunEnd($at + 2, Tables::SIGIL_INLINE_EXTENSION_REST);
            if ($end < 0 || ($this->code($end) === Atom::EXTENSION_TAIL_CODE && ($this->leaf->kinds[$end] ?? null) !== PlanLeaf::TEXT)) {
                return self::UNKNOWN;
            }
            if ($this->code($end) === Atom::EXTENSION_TAIL_CODE) {
                $this->leaf->extensions[$end] = $at;

                return self::NO_NAME;
            }
        }
        if (!PlanCharacterClasses::contains($first, Tables::SIGIL_SYMBOL_FIRST)) {
            return self::NO_NAME;
        }
        if (($this->leaf->kinds[$at + 1] ?? null) !== PlanLeaf::TEXT) {
            return self::UNKNOWN;
        }
        $end = $this->textRunEnd($at + 2, Tables::SIGIL_SYMBOL_REST);
        if ($end < 0) {
            return self::UNKNOWN;
        }

        return $this->code($end) === Atom::SYMBOL_END_CODE
            && !PlanCharacterClasses::contains($this->code($end - 1), Atom::SYMBOL_TRIM) ? self::NAME : self::NO_NAME;
    }
}
