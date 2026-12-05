<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['9385848af6d21b1f'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('text', $record);
        $b = '{=';
        return is_string($a) && str_starts_with($a, $b);
    };

    return $functions;
};