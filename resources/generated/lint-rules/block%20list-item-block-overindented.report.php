<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['46d4ed08ee22f7a5'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'line', 'end');
    };
    $functions['7187790c787e096b'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->simpleRelatedField($record, 'item_owner', 'content_column');
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->simpleRelatedField($record, 'item_owner', 'content_column'));
        $sum += self::integer(1);
        return $sum;
    };

    return $functions;
};