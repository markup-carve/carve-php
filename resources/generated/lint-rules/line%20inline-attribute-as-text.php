<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['8dd7b1ae5cce0cb3'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(in_array($record->leaf ?? null, self::set('text_leaves'), true)) === false) {
            return false;
        }
        if (self::truthy(self::containsValue($this->field('text', $record), '{')) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};