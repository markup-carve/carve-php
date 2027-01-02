<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Generated\CharacterTables;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\UnicodeTables;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Option\HeadingIds;
use Normalizer;
use function in_array;
use function is_string;

/**
 * Heading slugs (C2-H-143 to C2-H-148).
 *
 * @internal
 */
final class Slug
{
    /**
     * C2-H-131: the policies that lower the slug.
     *
     * @var array<\MarkupCarve\Carve\Option\HeadingIds>
     */
    private const LOWERED = [HeadingIds::Lower, HeadingIds::AsciiLower, HeadingIds::AsciiStrictLower];

    /**
     * C2-H-131: the policies that transliterate the slug to ASCII.
     *
     * @var array<\MarkupCarve\Carve\Option\HeadingIds>
     */
    private const TRANSLITERATED = [HeadingIds::Ascii, HeadingIds::AsciiLower, HeadingIds::AsciiStrict, HeadingIds::AsciiStrictLower];

    /**
     * @param string $plain The plain text of the heading (C2-H-143).
     * @param \MarkupCarve\Carve\Option\HeadingIds $policy C2-H-131.
     *
     * @return string
     */
    public static function of(string $plain, HeadingIds $policy): string
    {
        // C2-H-143: one byte class, linear; measured faster than strcspn over the 128 high bytes.
        if (preg_match('/[\x80-\xff]/', $plain) !== 1) {
            // ASCII: NFC, the removed and the reversed characters (all outside ASCII) change nothing.
            $slug = self::hyphenate($plain);
            if (in_array($policy, self::LOWERED, true)) {
                $slug = strtolower($slug);
            }

            return $slug === '' ? 's' : (ctype_digit($slug[0]) ? 's-' . $slug : $slug);
        }
        // C2-H-144: NFC first, then the removed characters.
        $text = Normalizer::normalize($plain, Normalizer::FORM_C);
        $text = is_string($text) ? $text : $plain;
        $text = str_replace(Tables::SLUG_REMOVED, '', $text);
        // C2-H-145
        $text = strtr($text, Tables::SLUG_REVERSED);
        $slug = self::hyphenate($text);
        if (in_array($policy, self::TRANSLITERATED, true)) {
            $transliterated = self::ascii($slug);
            $slug = $policy === HeadingIds::AsciiStrict || $policy === HeadingIds::AsciiStrictLower
                ? trim((string)preg_replace('/[^A-Za-z0-9]+/u', '-', $transliterated), '-')
                : self::hyphenate($transliterated);
        }
        if (in_array($policy, self::LOWERED, true)) {
            $slug = self::lower($slug);
        }
        // C2-H-148
        if ($slug === '') {
            return 's';
        }

        // C2-H-148: anchored, one character, constant time.
        return Chars::inRanges(Chars::at($slug, 0), UnicodeTables::UNICODE_NUMBER_RANGES) ? 's-' . $slug : $slug;
    }

    /**
     * C2-H-146: every byte at or above 0x80 belongs to a character at or above U+0080, so the run test
     * is bytewise and linear.
     *
     * @param string $text
     *
     * @return string
     */
    private static function hyphenate(string $text): string
    {
        // C2-H-146: one negated byte class run, linear.
        return trim((string)preg_replace('/[^A-Za-z0-9\x80-\xff]+/', '-', $text), '-');
    }

    /**
     * C2-H-147: each character lowered on its own, with no context.
     *
     * @param string $text
     *
     * @return string
     */
    private static function lower(string $text): string
    {
        // C2-H-147: one byte class, linear; measured faster than strcspn over the 128 high bytes.
        if (preg_match('/[\x80-\xff]/', $text) !== 1) {
            return strtolower($text);
        }
        // C2-H-147: the empty pattern splits per UTF-8 character, linear.
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            return strtolower($text);
        }
        $out = '';
        foreach ($chars as $ch) {
            $out .= mb_strtolower($ch, 'UTF-8');
        }

        return strtr($out, CharacterTables::LOWER);
    }

    /**
     * C2-H-147: table folds, canonical decomposition, removal of U+0300 to U+036F, then recomposition.
     *
     * @param string $text
     *
     * @return string
     */
    private static function ascii(string $text): string
    {
        $nfd = Normalizer::normalize(strtr($text, Tables::SLUG_FOLDS), Normalizer::FORM_D);
        $withoutMarks = (string)preg_replace('/[\x{0300}-\x{036F}]/u', '', is_string($nfd) ? $nfd : $text);

        return Normalizer::normalize($withoutMarks, Normalizer::FORM_C) ?: $withoutMarks;
    }
}
