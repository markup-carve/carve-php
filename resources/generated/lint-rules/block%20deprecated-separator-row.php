<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['cf90f2778be90c2f'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\s*\\|(?:\\s*[-:]*-[-:]*\\s*\\|)+\\s*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['b2deeee8fa9d086d'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('line.prev.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[^|]*\\|(?:\\s*[-:]*-[-:]*\\s*\\|)*\\s*[-:]*-[-:]*\\s*\\S\\s*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'line.prev.text',
), $record));
        return true;
    };
    $functions['541e79ac3a9d8358'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->index ?? null) === (1))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block deprecated-separator-row']['cf90f2778be90c2f']($record)) === false) {
            return false;
        }
        if (self::truthy(self::containsValue($this->field('line.prev.text', $record), '|')) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['block deprecated-separator-row']['b2deeee8fa9d086d']($record)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};