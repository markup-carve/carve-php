<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['08e87c90716e1c6f'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^::?[ \\t]+(?<marker>>|[-*]|[0-9]{1,9}[.)])[ \\t]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['e3e39daaf2ccef73'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['marker'][0] ?? null;
    };
    $functions['237688d7abf8349a'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['marker'][1] ?? null;
    };

    return $functions;
};