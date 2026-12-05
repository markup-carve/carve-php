<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['992d74f8375c129d'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy($this->field('prev', $record) !== null) === false) {
            return false;
        }
        if (self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'caption',
  1 => 'paragraph',
)), true)) === false) {
            return false;
        }
        if (self::truthy((($this->simpleRelatedField($record, 'prev', 'leaf_id')) === ($record->leaf_id ?? null))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->simpleRelatedField($record, 'prev', 'blank')))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};