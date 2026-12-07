<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['6a11ca1a1604cc0f'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^:[ \\t]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['f40d32d2f8c3c22e'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->leaf ?? null) === ('definition_term'))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($record->leaf_first ?? null))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line description-term-multi-line']['6a11ca1a1604cc0f']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};