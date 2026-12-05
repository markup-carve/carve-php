<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['c9cd5bb56b116f40'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'owner', 'opener_start');
    };
    $functions['19924e22e3148f13'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'owner', 'end');
    };
    $functions['f5f8dfde650f34bd'] = function (stdClass $record) use (&$functions): mixed {
        return $record->key ?? null;
    };

    return $functions;
};