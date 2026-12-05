<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['4d51568282194e56'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->kind ?? null) === ('key'))) === false) {
            return false;
        }
        if (self::truthy((($record->key ?? null) === ('widths'))) === false) {
            return false;
        }
        if (self::truthy($record->last_key ?? null) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($record->kept ?? null))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('gt', $record->entry_total ?? null, 100)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};