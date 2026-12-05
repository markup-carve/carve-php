<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['c2d715d39271b3cd'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['lines'][0] ?? null;
    };
    $functions['a2ea093ed90664c4'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['lines'][1] ?? null;
    };

    return $functions;
};