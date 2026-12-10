<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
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
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) : mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) : mixed {
        return $record->end ?? null;
    };

    return $functions;
};