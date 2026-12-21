<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;

/**
 * The attribute block of a node as text, for the degraded forms and the derived text of a note (C2-H-139).
 *
 * @internal
 */
final class AttributeText
{
    /**
     * C2-H-139: id, classes, language, keys.
     *
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param string|null $lang
     *
     * @return string
     */
    public static function of(?Attrs $attrs, ?string $lang): string
    {
        $parts = [];
        if ($attrs?->id !== null) {
            $parts[] = '#' . $attrs->id;
        }
        foreach ($attrs !== null ? $attrs->classes : [] as $class) {
            $parts[] = '.' . $class;
        }
        if ($lang !== null) {
            $parts[] = ':' . $lang;
        }
        foreach ($attrs !== null ? $attrs->pairs : [] as [$k, $v]) {
            $bare = strpbrk($v, Tables::ATTR_UNQUOTED_VALUE_EXCLUDED . "\n") === false;
            $parts[] = $v === '' ? $k : $k . '=' . ($bare ? $v : '"' . addcslashes($v, '"\\') . '"');
        }

        return $parts === [] ? '' : '{' . implode(' ', $parts) . '}';
    }
}
