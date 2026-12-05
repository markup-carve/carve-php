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
    $functions['16521d962bbcf3f3'] = function (stdClass $record) use (&$functions): mixed {
        $a = (self::integer($this->groups['pair'][1] ?? null) - self::integer($record->start ?? null));
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer((self::integer($this->groups['pair'][1] ?? null) - self::integer($record->start ?? null)));
        $sum += self::integer(1);
        return $sum;
    };
    $functions['4b1a7b896499bfb8'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), (self::integer($this->groups['pair'][1] ?? null) - self::integer($record->start ?? null)), $functions['16521d962bbcf3f3']($record), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[A-Za-z0-9]$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'slice' => 
  array (
    0 => 
    array (
      'f' => 'text',
    ),
    1 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'pair',
          'at' => 'end',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
    2 => 
    array (
      'add' => 
      array (
        0 => 
        array (
          'sub' => 
          array (
            0 => 
            array (
              'match' => 'pair',
              'at' => 'end',
            ),
            1 => 
            array (
              'f' => 'start',
            ),
          ),
        ),
        1 => 1,
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['cc34ac06060c5f3a'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['pair'][0] ?? null;
    };
    $functions['4e50f203f13666b4'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['pair'][1] ?? null;
    };

    return $functions;
};