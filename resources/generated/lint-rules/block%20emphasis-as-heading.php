<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['e6af3c1d73905122'] = function (stdClass $record) : mixed {
        $list = $this->field('node.children', $record);
        if (!is_array($list)) {
            return false;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if (in_array($this->simpleRelatedField($copy, 'item', 'type'), self::set(array (
  0 => 'emphasis',
  1 => 'strong',
)), true)) {
                return true;
            }
        }

        return false;
    };
    $functions['0fc1f0e30a638047'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->simpleRelatedField($record, 'item', 'value');
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\s*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'item.value',
), $record));
        return true;
    };
    $functions['d7c0bad39080de3d'] = function (stdClass $record) : mixed {
        $list = $this->field('node.children', $record);
        if (!is_array($list)) {
            return 0;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if ((self::truthy((($this->simpleRelatedField($copy, 'item', 'type')) !== ('comment'))) && self::truthy((!self::truthy((self::truthy((($this->simpleRelatedField($copy, 'item', 'type')) === ('text'))) && self::truthy($this->generatedRuleCache['block emphasis-as-heading']['0fc1f0e30a638047']($copy)))))))) {
                $found++;
            }
        }

        return $found;
    };
    $functions['4b0d49af17510d97'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['block emphasis-as-heading']['e6af3c1d73905122']($record)) === false) {
            return false;
        }
        if (self::truthy((($this->generatedRuleCache['block emphasis-as-heading']['d7c0bad39080de3d']($record)) === (1))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};