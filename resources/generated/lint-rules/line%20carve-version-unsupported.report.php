<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['828640b576d2f307'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $record->raw_body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^%%.*?carve-version:[ \\t]*(?<v>0*[1-9][0-9]*(?:\\.[0-9]+)*|0+\\.0*(?:[3-9]|[1-9][0-9]+)(?:\\.[0-9]+)*|0+\\.0*2(?:\\.0+)*\\.0*[1-9][0-9]*(?:\\.[0-9]+)*)(?:[ \\t;]|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'raw_body',
), $record));
        return true;
    };
    $functions['fda3aad7bea6e2ca'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['line carve-version-unsupported']['828640b576d2f307']($record)) ? $this->groups['v'][0] ?? null : -1;
    };
    $functions['484891f4a6970caa'] = function (stdClass $record) : mixed {
        $a = $this->variable('numeric_at', $record);
        $b = $this->groups['v'][0] ?? null;
        return $a === $b;
    };
    $functions['c018e45d0824debd'] = function (stdClass $record) : mixed {
        return $this->groups['v'][0] ?? null;
    };
    $functions['b1c2dad93caee862'] = function (stdClass $record) : mixed {
        return $this->groups['v'][1] ?? null;
    };
    $functions['30645f20fe32c66f'] = function (stdClass $record) : mixed {
        $encoded = json_encode(Utf8::repair(self::string(self::sliceValue($record->raw_body ?? null, (self::integer($this->groups['v'][0] ?? null) - self::integer($record->body_start ?? null)), (self::integer($this->groups['v'][1] ?? null) - self::integer($record->body_start ?? null)), true))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return substr($encoded, 1, -1);
    };

    return $functions;
};