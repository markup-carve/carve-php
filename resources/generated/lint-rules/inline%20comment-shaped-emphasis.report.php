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
    $functions['36a558f792d0ff97'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^/\\*', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['78145499db167071'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('\\*/$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['9b3364fa2e13afd3'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->type ?? null) === ('emphasis'))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['inline comment-shaped-emphasis']['36a558f792d0ff97']($record)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['inline comment-shaped-emphasis']['78145499db167071']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['e2ac7fdf593c7128'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\*/', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['ec69b804bb87e956'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('/\\*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['92e05aa4b222a142'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->type ?? null) === ('strong'))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['inline comment-shaped-emphasis']['e2ac7fdf593c7128']($record)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['inline comment-shaped-emphasis']['ec69b804bb87e956']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};