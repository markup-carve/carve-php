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
    $functions['26b55cfa82069780'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), (self::integer($this->groups['dest'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['dest'][1] ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('[^)\\s]', '');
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
          'match' => 'dest',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
    2 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'dest',
          'at' => 'end',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['e11f5bc06b7711f8'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(self::compareValue('ge', $this->groups['link'][0] ?? null, 0)) === false) {
            return false;
        }
        if (self::truthy($functions['26b55cfa82069780']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['a6d6d5b124785bad'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['link'][0] ?? null;
    };
    $functions['caba8dc10b5f6edc'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['link'][1] ?? null;
    };

    return $functions;
};