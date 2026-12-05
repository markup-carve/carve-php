<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['64ecc69d965aa4f7'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $record->value ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[0-9]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'value',
), $record));
        return true;
    };
    $functions['b7b7ed7336b60df1'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->kind ?? null) === ('key'))) === false) {
            return false;
        }
        if (self::truthy($record->last_key ?? null) === false) {
            return false;
        }
        if (self::truthy($functions['64ecc69d965aa4f7']($record)) === false) {
            return false;
        }
        if (self::truthy((self::truthy((self::truthy((($record->key ?? null) === ('footer-rows'))) && self::truthy(self::compareValue('gt', $this->variable('count', $record), $this->variable('below', $record))))) || self::truthy((self::truthy((($record->key ?? null) === ('header-rows'))) && self::truthy(self::compareValue('gt', $this->variable('count', $record), $this->variable('all_rows', $record))))))) === false) {
            return false;
        }
        return true;
    };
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

    return $functions;
};