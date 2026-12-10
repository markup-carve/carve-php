<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['c1923356a27dffca'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:-{3,}|_{3,})$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['06228aced5db0e64'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['line thematic-break-spelling']['c1923356a27dffca']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy(self::startsValue($record->body ?? null, '-')) && self::truthy((($this->simpleRelatedField($record, 'prev', 'leaf')) === ('paragraph'))) && self::truthy((!self::truthy($this->simpleRelatedField($record, 'prev', 'blank')))))))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy((($record->number ?? null) === (1))) && self::truthy((($record->body_start ?? null) === ($record->start ?? null))) && self::truthy((($record->body ?? null) === ('---'))))))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};