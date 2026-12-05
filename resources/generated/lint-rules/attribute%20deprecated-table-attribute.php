<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['2be66c1bae084b4e'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->kind ?? null) === ('key'))) === false) {
            return false;
        }
        if (self::truthy((($record->key ?? null) === ('header-rows'))) === false) {
            return false;
        }
        if (self::truthy($record->last_key ?? null) === false) {
            return false;
        }
        if (self::truthy((($this->simpleRelatedField($record, 'owner', 'format')) === ('pipe'))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};