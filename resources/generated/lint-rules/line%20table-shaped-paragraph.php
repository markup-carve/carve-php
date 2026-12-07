<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['6ec238b016f8b270'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('\\|(?:[ \\t]*\\{[^{}]*\\})?[ \\t\\x00]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['b727b3ee3c646646'] = function (stdClass $record) : mixed {
        if (self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'caption',
  1 => 'definition_term',
  2 => 'heading',
  3 => 'line',
  4 => 'paragraph',
)), true)) === false) {
            return false;
        }
        if (self::truthy(self::startsValue($record->body ?? null, '|')) === false) {
            return false;
        }
        if (self::truthy((($record->body ?? null) !== ('|'))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['line table-shaped-paragraph']['6ec238b016f8b270']($record)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};