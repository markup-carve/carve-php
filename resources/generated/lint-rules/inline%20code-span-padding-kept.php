<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['748000960aa5ed1c'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('node.value', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('[^ ]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'node.value',
), $record));
        return true;
    };
    $functions['451e88033dd02049'] = function (stdClass $record) : mixed {
        if (self::truthy((self::truthy($this->variable('tick_start', $record)) && self::truthy((!self::truthy($this->variable('tick_end', $record)))))) === true) {
            return true;
        }
        if (self::truthy((self::truthy((!self::truthy($this->variable('tick_start', $record)))) && self::truthy($this->variable('tick_end', $record)))) === true) {
            return true;
        }
        if (self::truthy((self::truthy($this->variable('space_start', $record)) && self::truthy($this->variable('space_end', $record)) && self::truthy($this->generatedRuleCache['inline code-span-padding-kept']['748000960aa5ed1c']($record)))) === true) {
            return true;
        }
        return false;
    };
    $functions['a1f1bd6c49161e40'] = function (stdClass $record) : mixed {
        $a = $this->field('node.value', $record);
        $b = '`';
        return is_string($a) && str_starts_with($a, $b);
    };
    $functions['4481470099584c65'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('node.value', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('`$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'node.value',
), $record));
        return true;
    };
    $functions['13c3d1a26e54be26'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('node.value', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('\\n$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'node.value',
), $record));
        return true;
    };
    $functions['eba4766b64676677'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['inline code-span-padding-kept']['4481470099584c65']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['inline code-span-padding-kept']['13c3d1a26e54be26']($record)))) === false) {
            return false;
        }
        return true;
    };
    $functions['4984f543f5a7c86c'] = function (stdClass $record) : mixed {
        $a = $this->field('node.value', $record);
        $b = ' ';
        return is_string($a) && str_starts_with($a, $b);
    };
    $functions['0746e3c7de98a8ec'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('node.value', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern(' $', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'node.value',
), $record));
        return true;
    };
    $functions['62d0bd962deacd53'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['inline code-span-padding-kept']['0746e3c7de98a8ec']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['inline code-span-padding-kept']['13c3d1a26e54be26']($record)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};