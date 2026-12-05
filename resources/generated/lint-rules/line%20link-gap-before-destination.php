<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['299a8dcb39e03f9a'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'caption',
  1 => 'definition_term',
  2 => 'heading',
  3 => 'line',
  4 => 'paragraph',
)), true)) === false) {
            return false;
        }
        if (self::truthy(self::containsValue($this->field('text', $record), ']')) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};