<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['d6b601e9836988d6'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy($this->field('leaf_next.blank', $record)) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('ge', $this->field('leaf_next.quote_marks', $record), $record->quote_depth ?? null)) === false) {
            return false;
        }
        return true;
    };
    $functions['102d5790f14b8546'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_start ?? null;
    };
    $functions['1bb43a8acc2c8790'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_end ?? null;
    };

    return $functions;
};