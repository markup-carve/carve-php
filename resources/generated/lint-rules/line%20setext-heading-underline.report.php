<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['dd0ff99718657094'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['run'][0] ?? null;
    };
    $functions['c402fbe5c4f436cb'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['run'][1] ?? null;
    };

    return $functions;
};