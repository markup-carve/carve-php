<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['794dad4c801f6b3c'] = function (stdClass $record) : mixed {
        $list = $this->field('node.children.0.children', $record);
        if (!is_array($list)) {
            return 0;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            $found++;
        }

        return $found;
    };
    $functions['33eac19a1e238ccb'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('\\\\[<^]\\s*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['b99b8c3fefaf1b18'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->source_format ?? null) === ('pipe'))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->field('node.span', $record) !== null))) === false) {
            return false;
        }
        if (self::truthy((($this->field('node.children.0.type', $record)) === ('cell_paragraph'))) === false) {
            return false;
        }
        if (self::truthy((($this->generatedRuleCache['block table-span-marker-blocked']['794dad4c801f6b3c']($record)) === (1))) === false) {
            return false;
        }
        if (self::truthy((($this->field('node.children.0.children.0.type', $record)) === ('text'))) === false) {
            return false;
        }
        if (self::truthy(in_array($this->field('node.children.0.children.0.value', $record), self::set(array (
  0 => '<',
  1 => '^',
)), true)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['block table-span-marker-blocked']['33eac19a1e238ccb']($record)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};