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
    $functions['c795dcb0856bfac7'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), (self::integer($this->groups['b'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['b'][1] ?? null) - self::integer($record->start ?? null)), true);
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
          'match' => 'b',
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
          'match' => 'b',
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
    $functions['d90c1ce9ec76b268'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), (self::integer($this->groups['name'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['name'][1] ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('[A-Za-z]', '');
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
          'match' => 'name',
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
          'match' => 'name',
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
    $functions['a623a6334a361a87'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((!self::truthy($functions['c795dcb0856bfac7']($record)))) === false) {
            return false;
        }
        if (self::truthy(((self::sliceValue($this->field('text', $record), (self::integer($this->groups['next'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['next'][1] ?? null) - self::integer($record->start ?? null)), true)) === (''))) === false) {
            return false;
        }
        if (self::truthy($functions['d90c1ce9ec76b268']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['02c25c5fbd81e6b4'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['s'][0] ?? null;
    };
    $functions['4a30cc7e4ee7d954'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['s'][1] ?? null;
    };

    return $functions;
};