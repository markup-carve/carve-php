<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['3a67493d0cc860c4'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['label'][0] ?? null;
    };
    $functions['cc8b8f60a5fae1f0'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['label'][1] ?? null;
    };

    return $functions;
};