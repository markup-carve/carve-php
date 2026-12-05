<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['d332094d733a1c4e'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->kind ?? null) === ('key'))) === false) {
            return false;
        }
        if (self::truthy(in_array($record->key ?? null, self::set(array (
  0 => 'aligns',
  1 => 'valigns',
)), true)) === false) {
            return false;
        }
        if (self::truthy($record->last_key ?? null) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};