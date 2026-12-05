<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['b5f10ae8e81ab0de'] = function (stdClass $record) use (&$functions): mixed {
        return !self::truthy(in_array($this->field('node.kind', $record), self::set(array (
  0 => 'apostrophe',
  1 => 'ellipsis',
  2 => 'em_dash',
  3 => 'en_dash',
  4 => 'left_double_quote',
  5 => 'left_single_quote',
  6 => 'right_double_quote',
  7 => 'right_single_quote',
)), true));
    };

    return $functions;
};