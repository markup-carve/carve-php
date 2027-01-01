<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use MarkupCarve\Carve\Inline\Content;
use MarkupCarve\Carve\Inline\InlineBuilder;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Inline\Scanner;
use MarkupCarve\Carve\Utf8;

/**
 * C2-W-097: spell image alternative text without letting its brackets or raw openers close the image early.
 *
 * @internal
 */
final class AltSource
{
    /**
     * C2-W-089, C2-W-097: the bracket count of C2-W-097 cannot see every atom (a label after `[^` is taken whole,
     * C2-I-076), so where its spelling does not read back as the image with its alt, the alt is written with its
     * brackets bare, then with each bracket without a partner escaped itself rather than the `]` of a `[^` pair, then
     * with every bracket escaped; the first of these that reads back is taken.
     *
     * @param string $alt
     * @param string|null $tail `()` or a label behind the image to read it back with, null for a collapsed or shortcut
     *   reference, whose alt is its label.
     * @param \MarkupCarve\Carve\Writer\TextWriteContext|null $context
     *
     * @return string
     */
    public static function image(string $alt, ?string $tail, ?TextWriteContext $context = null): string
    {
        $spelled = AltSpelling::spell($alt);
        if ($tail === null || !self::mayMisread($alt) || self::readsBack($spelled, $alt, $tail, $context)) {
            return $spelled;
        }
        $forms = [
            AltSpelling::spell($alt, bare: true),
            AltSpelling::spell($alt, swap: false),
            AltSpelling::spell($alt, every: true),
        ];
        foreach ($forms as $form) {
            if ($form !== $spelled && self::readsBack($form, $alt, $tail, $context)) {
                $context?->noteOtherAltForm();

                return $form;
            }
        }

        return $spelled;
    }

    /**
     * Whether `$alt` holds a bracket beside a form that changes how brackets pair: a caret (C2-I-087, C2-I-089), a tail
     * or label glued to a closing bracket (C2-I-066, C2-I-072), or the opener of an atom (C2-I-005).
     *
     * @param string $alt
     *
     * @return bool
     */
    private static function mayMisread(string $alt): bool
    {
        return strpbrk($alt, Atom::OPEN . Atom::CLOSE) !== false
            && (strpbrk($alt, Position::ALT_OPENERS) !== false || str_contains($alt, Atom::CLOSE . Atom::OPEN));
    }

    /**
     * Whether `![$spelled]$tail` reads as one image whose alt is `$alt` (C2-I-074).
     *
     * @param string $spelled
     * @param string $alt
     * @param string $tail
     * @param \MarkupCarve\Carve\Writer\TextWriteContext|null $context
     *
     * @return bool
     */
    private static function readsBack(string $spelled, string $alt, string $tail, ?TextWriteContext $context): bool
    {
        $source = '![' . $spelled . ']' . $tail;
        $cache = $context?->altReadback();
        $known = $cache?->get($source, $alt);
        if ($known !== null) {
            return $known;
        }

        $answer = self::reads($source, $alt);

        return $cache?->put($source, $alt, $answer) ?? $answer;
    }

    /**
     * C2-W-075: whether the sidecar source `$raw` of a reference image still reads as `$node`, which a caller may have
     * edited since the layout was taken.
     *
     * @param string $raw
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param \MarkupCarve\Carve\Writer\AltReadbackCache|null $cache
     *
     * @return bool
     */
    public static function spells(string $raw, AstNode $node, ?AltReadbackCache $cache = null): bool
    {
        $read = new NodeRead();
        $key = $read->string($node, 'key');
        if (!is_string($key)) {
            return false;
        }
        $alt = $read->alt($node) ?? '';
        $form = $read->string($node, 'refForm') ?? 'full';

        $source = '!' . $raw;
        $expected = $key . "\0" . $form . "\0" . $alt;
        $known = $cache?->get($source, $expected);
        if ($known !== null) {
            return $known;
        }

        $answer = self::readsAs($raw, $key, $form, $alt);

        return $cache?->put($source, $expected, $answer) ?? $answer;
    }

    /**
     * @param string $raw
     * @param string $key
     * @param string $form
     * @param string $alt
     *
     * @return bool
     */
    private static function readsAs(string $raw, string $key, string $form, string $alt): bool
    {
        $context = new InlineContext();
        $context->linkKeys[$key] = true;
        // C2-B-218: the record keeps the source bytes, and the node holds their repaired values.
        $source = '!' . Utf8::repairIfNeeded($raw);
        // The scan alone leaves an image open whose label holds a note opener that never closes.
        $read = InlineRunner::builders($source, [0, strlen($source)], $context);
        $image = $read[0] ?? null;

        return count($read) === 1 && $image instanceof InlineBuilder && $image->type === 'image'
            && $image->alt === $alt && $image->key === $key && $image->refForm === $form;
    }

    /**
     * Whether `![$candidate][]` reads as one image with the key `$key` and the alt `$alt`.
     *
     * @param string $candidate
     * @param string $key
     * @param string $alt
     * @param \MarkupCarve\Carve\Writer\AltReadbackCache|null $cache
     *
     * @return bool
     */
    public static function readsAsCollapsed(string $candidate, string $key, string $alt, ?AltReadbackCache $cache = null): bool
    {
        $raw = '[' . $candidate . '][]';
        $source = '!' . $raw;
        $expected = $key . "\0collapsed\0" . $alt;
        $known = $cache?->get($source, $expected);
        if ($known !== null) {
            return $known;
        }

        $answer = self::readsAs($raw, $key, 'collapsed', $alt);

        return $cache?->put($source, $expected, $answer) ?? $answer;
    }

    /**
     * @param string $source
     * @param string $alt
     *
     * @return bool
     */
    private static function reads(string $source, string $alt): bool
    {
        // The scan alone decides whether the brackets form one image; the delimiter pass leaves a formed node whole.
        $read = (new Scanner(new Content($source, [0, strlen($source)]), new InlineContext(), 0))->scan();
        $node = $read[0][1] ?? null;

        return count($read) === 1 && $read[0][0] === Scanner::NODE && $node instanceof InlineBuilder && $node->type === 'image'
            && $node->alt === $alt;
    }

    /**
     * C2-I-066 to C2-I-069: the end of the link tail whose `(` is at `$at` of `$alt`, or -1; it stands on one line.
     * The writer doubles every backslash before punctuation (C2-W-097), so no backslash of the alt escapes a parenthesis.
     *
     * @param string $alt
     * @param int $at
     *
     * @return int
     */
    public static function tailEnd(string $alt, int $at): int
    {
        $level = 0;
        $length = strlen($alt);
        $p = $at + 1;
        for (; $p < $length && !in_array($alt[$p], [' ', "\t", "\n"], true); $p++) {
            if ($alt[$p] === Atom::TAIL) {
                $level++;
            } elseif ($alt[$p] === Atom::TAIL_END && $level-- === 0) {
                return $p + 1;
            }
        }

        return $level === 0 && ($alt[$p] ?? '') === ' ' ? self::titleTailEnd($alt, $p + 1) : -1;
    }

    /**
     * C2-I-068: the end of a quoted title at `$at` of `$alt`, optional spaces and `)`, or -1.
     *
     * @param string $alt
     * @param int $at
     *
     * @return int
     */
    private static function titleTailEnd(string $alt, int $at): int
    {
        $quote = $alt[$at] ?? '';
        if (!isset(Shape::LINK_QUOTES[$quote])) {
            return -1;
        }
        $q = $at + 1 + strcspn($alt, $quote . "\n", $at + 1);
        if (($alt[$q] ?? '') !== $quote) {
            return -1;
        }
        $q++;
        $q += strspn($alt, ' ', $q);

        return ($alt[$q] ?? '') === Atom::TAIL_END ? $q + 1 : -1;
    }
}
