<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Generated\CharacterTables;
use MarkupCarve\Carve\Inline\Chars;

/**
 * C2-W-119: the extended grapheme clusters of a text by UAX #29 of Unicode 18.0.0, read from the engine's own tables, since
 * ICU follows the host. What stands before the current code point is carried forward.
 *
 * @internal
 */
final class TextClusters
{
    /**
     * @var int
     */
    private const CR = 1;

    /**
     * @var int
     */
    private const LF = 2;

    /**
     * @var int
     */
    private const CONTROL = 3;

    /**
     * @var int
     */
    private const EXTEND = 4;

    /**
     * @var int
     */
    private const ZWJ = 5;

    /**
     * @var int
     */
    private const REGIONAL_INDICATOR = 6;

    /**
     * @var int
     */
    private const PREPEND = 7;

    /**
     * @var int
     */
    private const SPACING_MARK = 8;

    /**
     * @var int
     */
    private const L = 9;

    /**
     * @var int
     */
    private const V = 10;

    /**
     * @var int
     */
    private const T = 11;

    /**
     * @var int
     */
    private const LV = 12;

    /**
     * @var int
     */
    private const LVT = 13;

    /**
     * @var int
     */
    private const CLASS_BITS = 15;

    /**
     * @var int
     */
    private const WIDE = 16;

    /**
     * @var int
     */
    private const PICTOGRAPHIC = 32;

    /**
     * @var int
     */
    private const CONSONANT = 64;

    /**
     * @var int
     */
    private const LINKER = 128;

    /**
     * @var int
     */
    private const EXTENDER = 256;

    /**
     * @var int
     */
    private const KNOWN_LIMIT = 8192;

    /**
     * The break class and the properties of the characters read so far.
     *
     * @var array<array-key, int>
     */
    private array $known = [];

    /**
     * The break class of the code point before, 0 for one without a class.
     */
    private int $before = 0;

    /**
     * The regional indicators that end at the code point before.
     */
    private int $indicators = 0;

    /**
     * GB9c: the last code point that is no Indic extender without the linker property is a linker.
     */
    private bool $isLinked = false;

    /**
     * GB11: the last code point that is not Extend is pictographic, read before a joiner and at it.
     */
    private bool $isPictographic = false;

    private bool $isJoinedPictographic = false;

    public function width(string $text): int
    {
        $this->before = $this->indicators = 0;
        $this->isLinked = $this->isPictographic = $this->isJoinedPictographic = false;
        $width = 0;
        $isWide = false;
        $isPlain = true;
        foreach (mb_str_split($text, 1, 'UTF-8') as $at => $char) {
            $traits = $this->known[$char] ?? $this->read($char);
            $class = $traits & self::CLASS_BITS;
            // Most clusters are one code point that no rule but the last reads.
            if ($isPlain && ($traits & ~self::WIDE) === 0) {
                $width += $at === 0 ? 0 : ($isWide ? 2 : 1);
                $isWide = $traits !== 0;

                continue;
            }
            if ($at > 0 && $this->breaksBefore($traits, $class)) {
                $width += $isWide ? 2 : 1;
                $isWide = false;
            }
            $isWide = $isWide || ($traits & self::WIDE) !== 0;
            $this->advance($traits, $class);
            $isPlain = $class === 0 && !$this->isLinked && !$this->isPictographic;
        }

        return $width + ($isWide ? 2 : 1);
    }

    private function read(string $char): int
    {
        $code = Chars::at($char, 0);
        if (count($this->known) >= self::KNOWN_LIMIT) {
            $this->known = [];
        }

        $traits = $this->property(CharacterTables::BREAKS, $code, 3);
        $traits |= $this->property(CharacterTables::WIDE, $code) * self::WIDE;
        $traits |= $this->property(CharacterTables::PICTOGRAPHIC, $code) * self::PICTOGRAPHIC;
        $traits |= $this->property(CharacterTables::INDIC_CONSONANT, $code) * self::CONSONANT;
        $traits |= $this->property(CharacterTables::INDIC_LINKER, $code) * self::LINKER;
        $traits |= $this->property(CharacterTables::INDIC_EXTEND, $code) * self::EXTENDER;

        return $this->known[$char] = $traits;
    }

    private function breaksBefore(int $traits, int $class): bool
    {
        // GB3 to GB5.
        if ($this->before === self::CR && $class === self::LF) {
            return false;
        }
        if ($this->isControl($this->before) || $this->isControl($class)) {
            return true;
        }

        return !$this->joinsHangul($class) && !$this->joinsCluster($traits, $class);
    }

    private function isControl(int $class): bool
    {
        return $class >= self::CR && $class <= self::CONTROL;
    }

    /**
     * GB6 to GB8: no break inside a Hangul syllable.
     */
    private function joinsHangul(int $class): bool
    {
        return match ($this->before) {
            self::L => $class === self::L || $class === self::V || $class === self::LV || $class === self::LVT,
            self::LV, self::V => $class === self::V || $class === self::T,
            self::LVT, self::T => $class === self::T,
            default => false,
        };
    }

    /**
     * GB9 to GB13: whether the code point joins the cluster before it by what it is or by what came before.
     */
    private function joinsCluster(int $traits, int $class): bool
    {
        return match (true) {
            // GB9, GB9a, GB9b.
            $class === self::EXTEND, $class === self::ZWJ, $class === self::SPACING_MARK, $this->before === self::PREPEND => true,
            $this->isLinked && ($traits & self::CONSONANT) !== 0 => true,
            $this->before === self::ZWJ && $this->isJoinedPictographic => ($traits & self::PICTOGRAPHIC) !== 0,
            // GB12, GB13: regional indicators pair from the start of their run.
            default => $class === self::REGIONAL_INDICATOR && $this->indicators % 2 === 1,
        };
    }

    private function advance(int $traits, int $class): void
    {
        $isLinker = ($traits & self::LINKER) !== 0;
        if ($isLinker || ($traits & self::EXTENDER) === 0) {
            $this->isLinked = $isLinker;
        }
        $this->isJoinedPictographic = $this->isPictographic;
        if ($class !== self::EXTEND) {
            $this->isPictographic = ($traits & self::PICTOGRAPHIC) !== 0;
        }
        $this->indicators = $class === self::REGIONAL_INDICATOR ? $this->indicators + 1 : 0;
        $this->before = $class;
    }

    /**
     * The value of a code point in a sorted table of ranges: the third number of its range, 1 where a range has two, 0
     * outside of them.
     *
     * @param list<int> $ranges
     * @param int $code
     * @param int $stride
     *
     * @return int
     */
    private function property(array $ranges, int $code, int $stride = 2): int
    {
        $low = 0;
        $high = intdiv(count($ranges), $stride) - 1;
        while ($low <= $high) {
            $middle = ($low + $high) >> 1;
            $offset = $middle * $stride;
            if ($code < $ranges[$offset]) {
                $high = $middle - 1;
            } elseif ($code > $ranges[$offset + 1]) {
                $low = $middle + 1;
            } else {
                return $stride === 3 ? $ranges[$offset + 2] : 1;
            }
        }

        return 0;
    }
}
