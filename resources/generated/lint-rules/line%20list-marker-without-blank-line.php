<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['2d35c13ccc49a117'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:[-*]|[0-9]{1,9}[.)]) [ \\t]*[^ \\t]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['8e7d3ed578d8d322'] = function (stdClass $record) : mixed {
        if (self::truthy($this->field('prev', $record) !== null) === false) {
            return false;
        }
        if (self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'definition_term',
  1 => 'paragraph',
)), true)) === false) {
            return false;
        }
        if (self::truthy((($this->simpleRelatedField($record, 'prev', 'leaf_id')) === ($record->leaf_id ?? null))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($record->leaf_first ?? null))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line list-marker-without-blank-line']['2d35c13ccc49a117']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};