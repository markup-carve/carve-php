<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['c5dbcd02796bfb2f'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('opener_text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[ \\t]*:{3,}[ \\t]*figure$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'opener_text',
), $record));
        return true;
    };
    $functions['1c1439057055ed16'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['block figure-group-nested']['c5dbcd02796bfb2f']($record)) === false) {
            return false;
        }
        if (self::truthy(self::containsValue($this->field('ancestors', $record), 'figure_group')) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};