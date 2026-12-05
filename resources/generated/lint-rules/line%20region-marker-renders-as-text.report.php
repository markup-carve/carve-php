<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['3f2652492c0ffbd3'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['m'][0] ?? null;
    };
    $functions['1bb43a8acc2c8790'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_end ?? null;
    };

    return $functions;
};