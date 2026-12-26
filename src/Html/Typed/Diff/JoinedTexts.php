<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use MarkupCarve\Carve\Ast\Node\Text;

/**
 * Adjacent texts read as one text, as a profile leaves them.
 *
 * @internal
 */
final class JoinedTexts
{
    /**
     * @template T
     *
     * @param list<T> $items
     */
    public static function hasJoints(array $items): bool
    {
        foreach ($items as $at => $item) {
            if ($item instanceof Text && ($items[$at + 1] ?? null) instanceof Text) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template T
     *
     * @param list<T> $items
     *
     * @return list<T|\MarkupCarve\Carve\Ast\Node\Text>
     */
    public static function of(array $items): array
    {
        if (!self::hasJoints($items)) {
            return $items;
        }
        $out = [];
        $text = '';
        foreach ($items as $at => $item) {
            if (!$item instanceof Text) {
                $out[] = $item;

                continue;
            }
            $text .= $item->value;
            if (!($items[$at + 1] ?? null) instanceof Text) {
                $out[] = $text === $item->value ? $item : new Text($text);
                $text = '';
            }
        }

        return $out;
    }
}
