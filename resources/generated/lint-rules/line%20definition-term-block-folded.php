<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['db2c55e712a1b1a4'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->leaf ?? null) === ('definition_term'))) === false) {
            return false;
        }
        if (self::truthy($record->leaf_first ?? null) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};