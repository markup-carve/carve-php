<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['b8da2bf64d8e3508'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $this->field('last_line.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('[ \\t](?<block>\\{[ \\t]*[.#][^{}]*\\})[ \\t]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'last_line.text',
), $record));
        return true;
    };

    return $functions;
};