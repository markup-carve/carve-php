<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['db8e3cc24a630425'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('table_below.raw_body', $record);
        $b = '+';
        return is_string($a) && str_starts_with($a, $b);
    };

    return $functions;
};