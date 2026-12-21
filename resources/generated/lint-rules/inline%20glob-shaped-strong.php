<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['9c71c55072c56dc2'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\*\\.[\\s\\S]*\\*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['a3112643ad6ee5c6'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('(?:[, \\t\\n]|\\xC2\\xA0)\\*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) : mixed {
        return $record->end ?? null;
    };
    $functions['f42d89785647b8fa'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'f' => 'end',
  ),
  'field' => 'text',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['c817749ee8bf1104'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'f' => 'end',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['54747e4cb0899e27'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = self::sliceValue($this->generatedRuleCache['inline glob-shaped-strong']['f42d89785647b8fa']($record), (self::integer($record->end ?? null) - self::integer($this->generatedRuleCache['inline glob-shaped-strong']['c817749ee8bf1104']($record))), null, false);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\.[A-Za-z0-9]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'slice' => 
  array (
    0 => 
    array (
      'lookup' => 
      array (
        'over' => 'line',
        'key' => true,
        'value' => true,
        'before' => true,
        'from' => 
        array (
          'f' => 'end',
        ),
        'field' => 'text',
      ),
    ),
    1 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'f' => 'end',
        ),
        1 => 
        array (
          'lookup' => 
          array (
            'over' => 'line',
            'key' => true,
            'value' => true,
            'before' => true,
            'from' => 
            array (
              'f' => 'end',
            ),
            'field' => 'start',
          ),
        ),
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['b6911b05e1bbe648'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['inline glob-shaped-strong']['9c71c55072c56dc2']($record)) === false) {
            return false;
        }
        if (self::truthy((self::truthy($record->glob_slash ?? null) || self::truthy((self::truthy($this->generatedRuleCache['inline glob-shaped-strong']['a3112643ad6ee5c6']($record)) && self::truthy($this->generatedRuleCache['inline glob-shaped-strong']['54747e4cb0899e27']($record)))))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};