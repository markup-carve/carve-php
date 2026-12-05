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
    $functions['8a18f639cc8645b2'] = function (stdClass $record) use (&$functions): mixed {
        return $record->key_end ?? null;
    };
    $functions['f5f8dfde650f34bd'] = function (stdClass $record) use (&$functions): mixed {
        return $record->key ?? null;
    };
    $functions['e9635c9214774611'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'owner', 'type');
    };
    $functions['01428cc2e8989974'] = function (stdClass $record) use (&$functions): mixed {
        return $record->value ?? null;
    };

    return $functions;
};