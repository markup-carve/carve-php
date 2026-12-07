<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['da82462f7a48fe59'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('line.prev.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[ \\t]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'line.prev.text',
), $record));
        return true;
    };
    $functions['4757531dab760582'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('line.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^ {4,}[^ ]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'line.text',
), $record));
        return true;
    };
    $functions['0adc457c3f2685a9'] = function (stdClass $record) : mixed {
        if (self::truthy((($this->simpleRelatedField($record, 'parent', 'type')) === ('document'))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('gt', $this->simpleRelatedField($record, 'line', 'number'), 1)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block indented-code-block']['da82462f7a48fe59']($record)) === false) {
            return false;
        }
        if (self::truthy((($this->field('prev_type', $record)) !== ('list'))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block indented-code-block']['4757531dab760582']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};