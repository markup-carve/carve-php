<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['08aa5783b8bb4d5e'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['c'][0] ?? null;
    };
    $functions['e1c31ea5d18bec1e'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['c'][1] ?? null;
    };

    return $functions;
};