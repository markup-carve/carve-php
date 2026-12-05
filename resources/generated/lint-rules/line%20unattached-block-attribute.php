<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['e9adb08f24f5627f'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->leaf ?? null) === ('paragraph'))) === false) {
            return false;
        }
        if (self::truthy($record->leaf_first ?? null) === false) {
            return false;
        }
        if (self::truthy((($record->shape ?? null) === ('attribute_line'))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($record->attached_here ?? null))) === false) {
            return false;
        }
        if (self::truthy((self::truthy((!self::truthy($this->field('leaf_next', $record) !== null))) || self::truthy($this->field('leaf_next.blank', $record)) || self::truthy($this->field('leaf_next.closes_container', $record)) || self::truthy((($this->field('leaf_next.leaf_id', $record)) !== ($record->leaf_id ?? null))))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};