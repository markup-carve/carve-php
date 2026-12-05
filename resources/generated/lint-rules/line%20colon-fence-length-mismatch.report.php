<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['9e231a25b2f5f81f'] = function (stdClass $record) use (&$functions): mixed {
        $a = self::lengthValue($record->body ?? null);
        $b = $this->field('open_colon.0.width', $record);
        return $a !== null && $b !== null && $a > $b;
    };
    $functions['597fd8dbaf1a5074'] = function (stdClass $record) use (&$functions): mixed {
        $list = $this->field('open_colon', $record);
        if (!is_array($list)) {
            return false;
        }
        $found = 0;
        foreach (array_slice($list, 1) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if (self::compareValue('le', $this->simpleRelatedField($copy, 'item', 'width'), self::lengthValue($copy->body ?? null))) {
                return true;
            }
        }

        return false;
    };
    $functions['d99dd4de986591d4'] = function (stdClass $record) use (&$functions): mixed {
        return !self::truthy($record->own_closer ?? null);
    };
    $functions['102d5790f14b8546'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_start ?? null;
    };
    $functions['1bb43a8acc2c8790'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_end ?? null;
    };
    $functions['8712e0c275d39801'] = function (stdClass $record) use (&$functions): mixed {
        $value = $record->body ?? null;
        return is_string($value) ? strlen($value) : (is_array($value) ? count($value) : 0);
    };
    $functions['b1d6316c91219872'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('open_colon.0.width', $record);
    };
    $functions['7ffb189bebbea210'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('open_colon.0.kind', $record);
    };
    $functions['60b7202cac886bba'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('open_colon.0.line', $record);
    };
    $functions['05bae5db49e24ca8'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('open_colon.0.column', $record);
    };

    return $functions;
};