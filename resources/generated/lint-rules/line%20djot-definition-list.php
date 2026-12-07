<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['ef5c767e3de0991c'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^:[ \\t]+[^ \\t]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['6577f1c9730049ac'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->leaf ?? null) === ('paragraph'))) === false) {
            return false;
        }
        if (self::truthy($record->leaf_first ?? null) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line djot-definition-list']['ef5c767e3de0991c']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};