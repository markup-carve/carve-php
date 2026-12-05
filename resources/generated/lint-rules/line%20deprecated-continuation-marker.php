<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['77a7528cf1b1503c'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), 0, (self::integer($record->body_start ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:[ \\t>]*|[ \\t]*(?:(?:>[ \\t]*)|(?:[-*]|\\.|[0-9]{1,9}[.)]|[A-Za-z][.)]|[IVXLCDMivxlcdm]{2,9}[.)])[ \\t]+)*(?:[-*]|\\.|[0-9]{1,9}[.)]|[A-Za-z][.)]|[IVXLCDMivxlcdm]{2,9}[.)])(?:[ \\t]+\\[[ xX]\\])?[ \\t]+)$', '');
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
          'f' => 'body_start',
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
    $functions['0272b3a07e7b80bc'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->body ?? null) === ('+'))) === false) {
            return false;
        }
        if (self::truthy($functions['77a7528cf1b1503c']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(in_array($record->leaf ?? null, self::set('row_leaves'), true)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};