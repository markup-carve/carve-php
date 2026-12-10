<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['f47f84805dad6fe6'] = function (stdClass $record) : mixed {
        return $this->field('text', $record);
    };
    $functions['082e8641fddaf640'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), (self::integer($this->groups['backslashes'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['open'][0] ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\\\(?:\\\\\\\\)*$', '');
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
          'match' => 'backslashes',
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
          'match' => 'open',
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
    $functions['aa728693b07ea9c1'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), (self::integer($this->groups['inner'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['inner'][1] ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[\\p{Zs}\\t\\n\\r\\f\\v]|[\\p{Zs}\\t\\n\\r\\f\\v]$', '');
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
          'match' => 'inner',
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
          'match' => 'inner',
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
    $functions['f132746f5c9af6c4'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), (self::integer($this->groups['inner'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['inner'][1] ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^=|=$', '');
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
          'match' => 'inner',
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
          'match' => 'inner',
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
    $functions['6266fbb4f98554d2'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), (self::integer($this->groups['before'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['before'][1] ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[\\p{L}\\p{N}]', '');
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
          'match' => 'before',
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
          'match' => 'before',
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
    $functions['8ee267fe46b9d001'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), (self::integer($this->groups['after'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['after'][1] ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[\\p{L}\\p{N}]', '');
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
          'match' => 'after',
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
          'match' => 'after',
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
    $functions['cea0a5babe3434dc'] = function (stdClass $record) : mixed {
        if (self::truthy((!self::truthy($this->generatedRuleCache['inline deprecated-bare-highlight']['082e8641fddaf640']($record)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['inline deprecated-bare-highlight']['aa728693b07ea9c1']($record)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['inline deprecated-bare-highlight']['f132746f5c9af6c4']($record)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['inline deprecated-bare-highlight']['6266fbb4f98554d2']($record)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['inline deprecated-bare-highlight']['8ee267fe46b9d001']($record)))) === false) {
            return false;
        }
        return true;
    };
    $functions['85f51e72376b1304'] = function (stdClass $record) : mixed {
        return $this->groups['open'][0] ?? null;
    };
    $functions['6aa75df738977dad'] = function (stdClass $record) : mixed {
        return $this->groups['close'][1] ?? null;
    };

    return $functions;
};