<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['fee4f4aa9d8bb5a5'] = function (stdClass $record) : mixed {
        $list = $this->field('node.attrs.keyValues', $record);
        if (!is_array($list)) {
            return false;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if ((($this->simpleRelatedField($copy, 'item', '0')) === ('table'))) {
                return true;
            }
        }

        return false;
    };
    $functions['0990a37267a08005'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('(?<lines>@lines:[^\\s}]*)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['2f3d8ec1bff61a69'] = function (stdClass $record) : mixed {
        if (self::truthy($this->field('node.options.lines', $record) !== null) === false) {
            return false;
        }
        if (self::truthy(in_array($this->field('node.options.code', $record), self::set(array (
  0 => 'csv',
  1 => 'tsv',
)), true)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block include-lines-table-rows-hint']['fee4f4aa9d8bb5a5']($record)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block include-lines-table-rows-hint']['0990a37267a08005']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};