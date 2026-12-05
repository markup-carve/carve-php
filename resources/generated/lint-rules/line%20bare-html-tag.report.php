<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['002cdf73bbb5e8bc'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['tag'][0] ?? null;
    };
    $functions['6830d1b064683262'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['tag'][1] ?? null;
    };

    return $functions;
};