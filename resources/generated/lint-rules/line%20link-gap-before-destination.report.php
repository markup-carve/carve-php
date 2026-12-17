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
    $functions['c7fc8287c03a221e'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), (self::integer($this->groups['dest'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['dest'][1] ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:\\s*(?:[A-Za-z][A-Za-z0-9+.\\-]*:|#)|[^/]*/)', '');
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
    $functions['31c9d8e2bb2eeeca'] = function (stdClass $record) : mixed {
        if (self::truthy(self::compareValue('ge', $this->groups['link'][0] ?? null, 0)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line link-gap-before-destination']['c7fc8287c03a221e']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['a6d6d5b124785bad'] = function (stdClass $record) : mixed {
        return $this->groups['link'][0] ?? null;
    };
    $functions['caba8dc10b5f6edc'] = function (stdClass $record) : mixed {
        return $this->groups['link'][1] ?? null;
    };

    return $functions;
};