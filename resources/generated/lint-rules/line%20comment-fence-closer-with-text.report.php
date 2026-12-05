<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['e035c07c9cee7090'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('leaf_head.text', $record), (self::integer($record->leaf_start ?? null) - self::integer($this->field('leaf_head.start', $record))), null, false);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?<op>%+)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'slice' => 
  array (
    0 => 
    array (
      'f' => 'leaf_head.text',
    ),
    1 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'f' => 'leaf_start',
        ),
        1 => 
        array (
          'f' => 'leaf_head.start',
        ),
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['4bf698470924ed35'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy((self::truthy((($record->leaf ?? null) === ('comment_block'))) && self::truthy((!self::truthy($record->leaf_first ?? null))))) ? (self::truthy($functions['e035c07c9cee7090']($record)) ? self::sliceValue(self::sliceValue($this->field('leaf_head.text', $record), (self::integer($record->leaf_start ?? null) - self::integer($this->field('leaf_head.start', $record))), null, false), 0, $this->groups['op'][1] ?? null, true) : '') : '';
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };

    return $functions;
};