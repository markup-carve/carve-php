<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['8c16ec623f793bc6'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), 0, (self::integer($record->opener_start ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:[^"]|"[^"]*")*?[{ \\t]loose(?:=|[ \\t}])', '');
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
          'f' => 'opener_start',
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
    $functions['27c10c4f34c0e5fc'] = function (stdClass $record) : mixed {
        if (self::truthy($record->attributed ?? null) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block deprecated-loose-attribute']['8c16ec623f793bc6']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};