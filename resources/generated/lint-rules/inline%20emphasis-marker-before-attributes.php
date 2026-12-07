<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['c018a44ae3e46fd0'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\*(?:[^\\\\*]|\\\\[\\s\\S])*\\*[\\s\\S]*\\*\\{', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['1d49e8e89d5741ae'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^/(?:[^\\\\/]|\\\\[\\s\\S])*/[\\s\\S]*/\\{', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['2f07773ffa46aecd'] = function (stdClass $record) : mixed {
        if (self::truthy((self::truthy((($record->type ?? null) === ('text_run'))) && self::truthy(self::containsValue($this->field('text', $record), '{')))) === true) {
            return true;
        }
        if (self::truthy((self::truthy((($record->type ?? null) === ('strong'))) && self::truthy($this->generatedRuleCache['inline emphasis-marker-before-attributes']['c018a44ae3e46fd0']($record)))) === true) {
            return true;
        }
        if (self::truthy((self::truthy((($record->type ?? null) === ('emphasis'))) && self::truthy($this->generatedRuleCache['inline emphasis-marker-before-attributes']['1d49e8e89d5741ae']($record)))) === true) {
            return true;
        }
        return false;
    };

    return $functions;
};