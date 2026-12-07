<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['7633dc40fc0b05c4'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^=?\\s*(?<prefix>(?<mark>[<>~][\\^v~]?|\\?[\\^v~])(?:\\{\\s*(?<block>[^{}]*?)\\s*\\})?)(?:[ \\t]\\s*\\S|[ \\t]\\s*$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['561eb53dd0d8ea7d'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^=?\\s*<[ \\t]\\s*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['ac7590c51b234a99'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->source_format ?? null) === ('pipe'))) === false) {
            return false;
        }
        if (self::truthy((self::truthy((!self::truthy(self::startsValue($this->field('text', $record), '=')))) || self::truthy($this->field('node.header', $record)))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block deprecated-cell-alignment']['7633dc40fc0b05c4']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['block deprecated-cell-alignment']['561eb53dd0d8ea7d']($record)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};