<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Inline\Chars;

/**
 * C2-W-119: the grapheme clusters of a text, from ICU where PHP has the function for it. Elsewhere a cluster is a code point
 * with the marks glued to it, a joined emoji, a flag or a Hangul syllable.
 *
 * @internal
 */
final readonly class TextClusters
{
    /**
     * The signs below the emoji blocks that stand in a joined emoji of Unicode (`emoji-zwj-sequences.txt`).
     *
     * @var array<int>
     */
    private const JOINED_SIGNS = [
        0x2194, 0x2195, 0x2620, 0x2640, 0x2642, 0x2695, 0x2696, 0x26A7, 0x26D3, 0x26F9,
        0x2708, 0x2744, 0x2764, 0x27A1, 0x2B1B,
    ];

    /**
     * @param string $text
     *
     * @return array<string>
     */
    public function of(string $text): array
    {
        if (function_exists('grapheme_str_split')) {
            $parts = grapheme_str_split($text);
            if (is_array($parts)) {
                return array_filter($parts, is_string(...));
            }
        }
        $out = [];
        $last = 0;
        $flag = false;
        $isEmoji = false;
        $n = strlen($text);
        for ($i = 0; $i < $n; $i += Chars::len($text, $i)) {
            $cp = Chars::at($text, $i);
            $char = substr($text, $i, Chars::len($text, $i));
            // A flag is two regional indicators.
            $flag = !$flag && $this->isRegional($cp) && $this->isRegional($last);
            if ($out !== [] && ($flag || Chars::isGlue($cp) || $this->joins($last, $cp, $isEmoji))) {
                $out[count($out) - 1] .= $char;
            } else {
                $out[] = $char;
                $isEmoji = $this->isEmoji($cp);
            }
            // Only one joiner joins.
            $isEmoji = $isEmoji && ($cp !== 0x200D || $last !== 0x200D);
            $last = $cp;
        }

        return $out;
    }

    private function isEmoji(int $cp): bool
    {
        return ($cp >= 0x1F300 && $cp <= 0x1FAFF) || in_array($cp, self::JOINED_SIGNS, true);
    }

    private function isRegional(int $cp): bool
    {
        return $cp >= 0x1F1E6 && $cp <= 0x1F1FF;
    }

    /**
     * Whether a cluster goes on at the second code point: an emoji behind a joiner, a skin tone, a part of a Hangul syllable.
     */
    private function joins(int $last, int $cp, bool $isEmoji): bool
    {
        if ($cp >= 0x1F3FB && $cp <= 0x1F3FF) {
            return true;
        }
        if ($last === 0x200D) {
            return $isEmoji && $this->isEmoji($cp);
        }

        return $this->joinsHangul($last, $cp);
    }

    private function joinsHangul(int $last, int $cp): bool
    {
        $isSyllable = $last >= 0xAC00 && $last <= 0xD7A3;
        if ($cp >= 0x1160 && $cp <= 0x11A7) {
            return ($last >= 0x1100 && $last <= 0x11A7) || ($isSyllable && ($last - 0xAC00) % 28 === 0);
        }
        if ($cp >= 0x11A8 && $cp <= 0x11FF) {
            return ($last >= 0x1160 && $last <= 0x11FF) || $isSyllable;
        }

        return $last >= 0x1100 && $last <= 0x115F && (($cp >= 0x1100 && $cp <= 0x115F) || ($cp >= 0xAC00 && $cp <= 0xD7A3));
    }
}
