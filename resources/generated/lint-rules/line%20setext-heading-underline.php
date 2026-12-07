<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['18cf497b930ca48c'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[ \\t]*(?:>[ \\t]+)*(?<run>={3,}|-{3,})[ \\t]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['fef0560de19fd354'] = function (stdClass $record) : mixed {
        $from = self::integer($this->groups['run'][0] ?? null);
        $line = $record->line->text ?? $record->text ?? '';
        $start = $record->line->start ?? $record->start ?? 0;
        return rtrim(substr($line, $from - $start), " \t");
    };
    $functions['b28e9c14083284d5'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['line setext-heading-underline']['18cf497b930ca48c']($record)) === false) {
            return false;
        }
        if (self::truthy($this->field('prev', $record) !== null) === false) {
            return false;
        }
        if (self::truthy((($this->simpleRelatedField($record, 'prev', 'leaf')) === ('paragraph'))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->simpleRelatedField($record, 'prev', 'blank')))) === false) {
            return false;
        }
        if (self::truthy((self::truthy(self::startsValue($this->generatedRuleCache['line setext-heading-underline']['fef0560de19fd354']($record), '-')) || self::truthy((self::truthy((($record->leaf ?? null) === ('paragraph'))) && self::truthy((($this->simpleRelatedField($record, 'prev', 'leaf_id')) === ($record->leaf_id ?? null))))))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};