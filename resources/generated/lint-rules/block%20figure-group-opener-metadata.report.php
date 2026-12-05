<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['55a5bdbbb4c83c0d'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'line', 'start');
    };
    $functions['46d4ed08ee22f7a5'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'line', 'end');
    };

    return $functions;
};