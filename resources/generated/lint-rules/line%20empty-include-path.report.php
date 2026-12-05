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
    $functions['08f1b70b6624a4e3'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), (self::integer($this->groups['include'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['include'][1] ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\{\\{ +#[A-Za-z0-9_][A-Za-z0-9_-]* +\\}\\}$', '');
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
          'match' => 'include',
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
          'match' => 'include',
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
    $functions['2227e54c84ef5e3e'] = function (stdClass $record) use (&$functions): mixed {
        return !self::truthy($functions['08f1b70b6624a4e3']($record));
    };
    $functions['c71dd9343f43251f'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['include'][0] ?? null;
    };
    $functions['2b88555f90cebe72'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['include'][1] ?? null;
    };
    $functions['ef6896766697d9fe'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['include'][0] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['include'][1] ?? null) - self::integer($record->start ?? null)))) : "";
    };

    return $functions;
};