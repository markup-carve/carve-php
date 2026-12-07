<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['83a51026d71e94b8'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^>[^ ]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['5b15e4881864d779'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->raw_body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^> ', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'raw_body',
), $record));
        return true;
    };
    $functions['670365414fdf9f88'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['line blockquote-marker-without-space']['83a51026d71e94b8']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['line blockquote-marker-without-space']['5b15e4881864d779']($record)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};