<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) : mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) : mixed {
        return $record->end ?? null;
    };
    $functions['c3dba389a7adb596'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^/', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['68a1b42de99b821c'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('node.children.0.value', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\*', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'node.children.0.value',
), $record));
        return true;
    };
    $functions['99b8168203ecb0f4'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('node.children.-1.value', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('\\*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'node.children.-1.value',
), $record));
        return true;
    };
    $functions['91b9f3390eeda198'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['inline comment-shaped-emphasis']['c3dba389a7adb596']($record)) === false) {
            return false;
        }
        if (self::truthy((($this->field('node.children.0.type', $record)) === ('text'))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['inline comment-shaped-emphasis']['68a1b42de99b821c']($record)) === false) {
            return false;
        }
        if (self::truthy((($this->field('node.children.-1.type', $record)) === ('text'))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['inline comment-shaped-emphasis']['99b8168203ecb0f4']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};