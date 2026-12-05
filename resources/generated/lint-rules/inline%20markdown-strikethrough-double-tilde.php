<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['4797637473033db4'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('text', $record);
        $b = '~~';
        return is_array($a) ? in_array($b, $a, true) : (is_string($a) && str_contains($a, $b));
    };

    return $functions;
};