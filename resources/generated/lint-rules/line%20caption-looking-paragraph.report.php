<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['01b33b500ba434ca'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(in_array($this->simpleRelatedField($record, 'next', 'leaf'), self::set('row_leaves'), true)) === true) {
            return true;
        }
        if (self::truthy(in_array($this->simpleRelatedField($record, 'next2', 'leaf'), self::set('row_leaves'), true)) === true) {
            return true;
        }
        return false;
    };
    $functions['102d5790f14b8546'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_start ?? null;
    };
    $functions['a36c77b85cfb4550'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->body_start ?? null;
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($record->body_start ?? null);
        $sum += self::integer(1);
        return $sum;
    };
    $functions['ff85285dc26fb235'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(in_array($this->simpleRelatedField($record, 'prev', 'leaf'), self::set('row_leaves'), true)) === true) {
            return true;
        }
        if (self::truthy(in_array($this->simpleRelatedField($record, 'prev2', 'leaf'), self::set('row_leaves'), true)) === true) {
            return true;
        }
        if (self::truthy(self::containsValue($this->field('prev.text', $record), '![')) === true) {
            return true;
        }
        if (self::truthy(self::containsValue($this->field('prev2.text', $record), '![')) === true) {
            return true;
        }
        return false;
    };

    return $functions;
};