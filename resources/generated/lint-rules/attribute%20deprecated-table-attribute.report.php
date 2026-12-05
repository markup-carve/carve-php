<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['b88521d13458bc79'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'owner', 'start');
    };
    $functions['19924e22e3148f13'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'owner', 'end');
    };

    return $functions;
};