<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['41a7432067173897'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['fence'][0] ?? null;
    };
    $functions['d7e0057bf65fd15a'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['fence'][1] ?? null;
    };

    return $functions;
};