<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['0c0e98f4a4bebdc5'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->leaf ?? null;
        $b = 'text_leaves';
        return in_array($a, self::set($b), true);
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['355c3756b4ffbc9f'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->body_start ?? null;
        $b = self::lengthValue($record->raw_body ?? null);
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($record->body_start ?? null);
        $sum += self::integer(self::lengthValue($record->raw_body ?? null));
        return $sum;
    };
    $functions['23149169ea41546a'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->raw_body ?? null;
        $b = 1;
        return is_string($a) ? self::slice($a, self::integer($b), null) : "";
    };
    $functions['47d887a888c79322'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->leaf ?? null;
        $b = 'frontmatter';
        return $a === $b;
    };

    return $functions;
};