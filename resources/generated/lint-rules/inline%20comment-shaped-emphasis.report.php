<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };
    $functions['c058c1ff52984f66'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^/\\*|\\*/$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['562cb5ac03112400'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->type ?? null) === ('emphasis'))) === false) {
            return false;
        }
        if (self::truthy($functions['c058c1ff52984f66']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['549ef98db4862677'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\*/|/\\*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['de300edcba32bf6a'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->type ?? null) === ('strong'))) === false) {
            return false;
        }
        if (self::truthy($functions['549ef98db4862677']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};