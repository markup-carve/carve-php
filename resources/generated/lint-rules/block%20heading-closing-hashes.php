<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['54943869224cf1fc'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->simpleRelatedField($record, 'line', 'body');
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:#+|=+)[ \\t]+[^ \\t].*?[ \\t](?<run>#+)$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'line.body',
), $record));
        return true;
    };
    $functions['065e96403dfcd088'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('last_line.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('(?:^|[ \\t])(?<run>#+)[ \\t]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'last_line.text',
), $record));
        return true;
    };
    $functions['c95b8ed5b523e1e2'] = function (stdClass $record) : mixed {
        if (self::truthy((self::truthy((($this->simpleRelatedField($record, 'last_line', 'number')) === ($this->simpleRelatedField($record, 'line', 'number')))) && self::truthy($this->generatedRuleCache['block heading-closing-hashes']['54943869224cf1fc']($record)))) === true) {
            return true;
        }
        if (self::truthy((self::truthy(self::compareValue('gt', $this->simpleRelatedField($record, 'last_line', 'number'), $this->simpleRelatedField($record, 'line', 'number'))) && self::truthy($this->generatedRuleCache['block heading-closing-hashes']['065e96403dfcd088']($record)))) === true) {
            return true;
        }
        return false;
    };

    return $functions;
};