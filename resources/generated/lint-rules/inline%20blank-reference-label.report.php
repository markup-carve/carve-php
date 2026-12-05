<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['f47f84805dad6fe6'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('text', $record);
    };
    $functions['82237369889cf365'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(self::compareValue('ge', $this->groups['caret'][0] ?? null, 0)) === true) {
            return true;
        }
        if (self::truthy(((self::sliceValue($this->field('text', $record), (self::integer((self::integer($this->groups['label'][0] ?? null) - self::integer($record->start ?? null))) - self::integer(1)), (self::integer($this->groups['label'][0] ?? null) - self::integer($record->start ?? null)), true)) === (']'))) === true) {
            return true;
        }
        return false;
    };
    $functions['3a67493d0cc860c4'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['label'][0] ?? null;
    };
    $functions['cc8b8f60a5fae1f0'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['label'][1] ?? null;
    };
    $functions['864d49e280acba69'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['label'][0] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['label'][1] ?? null) - self::integer($record->start ?? null)))) : "";
    };
    $functions['3c763781edbcd13d'] = function (stdClass $record) use (&$functions): mixed {
        $a = (self::integer($this->groups['label'][1] ?? null) - self::integer($record->start ?? null));
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer((self::integer($this->groups['label'][1] ?? null) - self::integer($record->start ?? null)));
        $sum += self::integer(1);
        return $sum;
    };
    $functions['18f527a9084ebdfe'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((self::truthy((((self::integer($this->groups['label'][0] ?? null) - self::integer($record->start ?? null))) === (0))) || self::truthy(((self::sliceValue($this->field('text', $record), (self::integer((self::integer($this->groups['label'][0] ?? null) - self::integer($record->start ?? null))) - self::integer(1)), (self::integer($this->groups['label'][0] ?? null) - self::integer($record->start ?? null)), true)) === ('
'))))) === false) {
            return false;
        }
        if (self::truthy(((self::sliceValue($this->field('text', $record), (self::integer($this->groups['label'][1] ?? null) - self::integer($record->start ?? null)), $functions['3c763781edbcd13d']($record), true)) === (':'))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::containsValue(self::sliceValue($this->field('text', $record), (self::integer($this->groups['label'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['label'][1] ?? null) - self::integer($record->start ?? null)), true), '
')))) === false) {
            return false;
        }
        return true;
    };
    $functions['22d8599e391da5de'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->groups['label'][1] ?? null;
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->groups['label'][1] ?? null);
        $sum += self::integer(1);
        return $sum;
    };
    $functions['9d087e5d7dd58ea8'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['label'][0] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer($functions['3c763781edbcd13d']($record))) : "";
    };

    return $functions;
};