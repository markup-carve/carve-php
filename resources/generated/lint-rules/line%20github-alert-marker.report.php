<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['1b33140a570bd061'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['mark'][0] ?? null;
    };
    $functions['0ee54e43e5575f7e'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['mark'][1] ?? null;
    };

    return $functions;
};