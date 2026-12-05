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
    $functions['82e09afcf59d8a6c'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), 0, (self::integer($this->groups['use'][0] ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('(?:^|[^\\\\])(?:\\\\\\\\)*$', '');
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
    1 => 0,
    2 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'use',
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
    $functions['82a886fd103c6b45'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['use'][0] ?? null;
    };
    $functions['718c0a642fba8508'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['use'][1] ?? null;
    };
    $functions['2f512653cd062e69'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['use'][0] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['use'][1] ?? null) - self::integer($record->start ?? null)))) : "";
    };

    return $functions;
};