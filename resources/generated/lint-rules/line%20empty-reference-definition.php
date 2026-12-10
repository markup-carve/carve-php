<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['aacae30a03a2f033'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?<def>\\[(?<label>[ \\t]*[^\\] \\t][^\\]]*)\\]:)$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['83f36489bc87ebe6'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\[\\^[ \\t]*\\]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['e22362fdf5303aa3'] = function (stdClass $record) : mixed {
        if (self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'caption',
  1 => 'definition_term',
  2 => 'heading',
  3 => 'line',
  4 => 'paragraph',
)), true)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line empty-reference-definition']['aacae30a03a2f033']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['line empty-reference-definition']['83f36489bc87ebe6']($record)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};