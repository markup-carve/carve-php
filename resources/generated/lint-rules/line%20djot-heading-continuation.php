<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['e63cceadea651347'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('\\S', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['90158d396443edd7'] = function (stdClass $record) : mixed {
        if (self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'caption',
  1 => 'definition_term',
  2 => 'heading',
  3 => 'line',
  4 => 'paragraph',
)), true)) === false) {
            return false;
        }
        if (self::truthy(self::startsValue($this->simpleRelatedField($record, 'prev', 'body'), '# ')) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line djot-heading-continuation']['e63cceadea651347']($record)) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('le', (self::integer($record->body_start ?? null) - self::integer($record->start ?? null)), (self::integer($this->simpleRelatedField($record, 'prev', 'body_start')) - self::integer($this->simpleRelatedField($record, 'prev', 'start'))))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};