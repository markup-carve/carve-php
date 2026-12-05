<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['422c5bd808663f90'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->source_format ?? null) === ('pipe'))) === false) {
            return false;
        }
        if (self::truthy($this->field('node.span', $record) !== null) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};