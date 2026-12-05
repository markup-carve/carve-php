<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['e75a201de4994b5c'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->simpleRelatedField($record, 'owner', 'body_rows');
        $b = $this->simpleRelatedField($record, 'owner', 'foot_rows');
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->simpleRelatedField($record, 'owner', 'body_rows'));
        $sum += self::integer($this->simpleRelatedField($record, 'owner', 'foot_rows'));
        return $sum;
    };
    $functions['a95c1dfd23343793'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->simpleRelatedField($record, 'owner', 'head_rows');
        $b = $this->simpleRelatedField($record, 'owner', 'body_rows');
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->simpleRelatedField($record, 'owner', 'head_rows'));
        $sum += self::integer($this->simpleRelatedField($record, 'owner', 'body_rows'));
        $sum += self::integer($this->simpleRelatedField($record, 'owner', 'foot_rows'));
        return $sum;
    };
    $functions['e9a9ec23b0f0f74d'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy(((self::lengthValue($record->value ?? null)) === (0))) ? '1' : $record->value ?? null;
    };
    $functions['e48a6ec0121e2904'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->key ?? null;
        $b = 'footer-rows';
        return $a === $b;
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };
    $functions['f5f8dfde650f34bd'] = function (stdClass $record) use (&$functions): mixed {
        return $record->key ?? null;
    };
    $functions['75df2e2ec55a01f6'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('count', $record);
    };
    $functions['09eac500ec3148e5'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('below', $record);
    };
    $functions['b8a73891d771ed6b'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('all_rows', $record);
    };

    return $functions;
};