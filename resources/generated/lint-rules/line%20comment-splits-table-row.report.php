<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['dd69b0064777dea3'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(self::startsValue($record->raw_body ?? null, '%%')) === false) {
            return false;
        }
        if (self::truthy((self::truthy(self::startsValue($this->field('table_above.raw_body', $record), '|')) || self::truthy(self::startsValue($this->field('table_above.raw_body', $record), '+')))) === false) {
            return false;
        }
        return true;
    };
    $functions['102d5790f14b8546'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_start ?? null;
    };
    $functions['355c3756b4ffbc9f'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->body_start ?? null;
        $b = self::lengthValue($record->raw_body ?? null);
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($record->body_start ?? null);
        $sum += self::integer(self::lengthValue($record->raw_body ?? null));
        return $sum;
    };
    $functions['b0107a7a64852248'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $record->raw_body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('\\|(?<pre>(?:[^|%]|%[^|%])*)%%[^|]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'raw_body',
), $record));
        return true;
    };
    $functions['ccb2c58de19a2be7'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((self::truthy(self::startsValue($record->raw_body ?? null, '|')) || self::truthy(self::startsValue($record->raw_body ?? null, '+')))) === false) {
            return false;
        }
        if (self::truthy($functions['b0107a7a64852248']($record)) === false) {
            return false;
        }
        if (self::truthy(in_array(self::sliceValue($record->raw_body ?? null, (self::integer((self::integer($this->groups['pre'][1] ?? null) - self::integer($record->body_start ?? null))) - self::integer(1)), (self::integer($this->groups['pre'][1] ?? null) - self::integer($record->body_start ?? null)), true), self::set(array (
  0 => ' ',
  1 => '	',
)), true)) === false) {
            return false;
        }
        return true;
    };
    $functions['33598dd0b7be1308'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->groups['pre'][1] ?? null;
        $b = 1;
        return self::integer($a) - self::integer($b);
    };

    return $functions;
};