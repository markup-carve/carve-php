<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['6e9dd00188884587'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('(?:^|\\n)[ \\t]*(?:carve|carve-version):[ \\t]*(?<v>0*[1-9][0-9]*(?:\\.[0-9]+)*|0+\\.0*(?:[3-9]|[1-9][0-9]+)(?:\\.[0-9]+)*|0+\\.0*2(?:\\.0+)*\\.0*[1-9][0-9]*(?:\\.[0-9]+)*)[ \\t]*(?:\\r?\\n|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['48c1b3a7c4af8140'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['block carve-version-unsupported']['6e9dd00188884587']($record)) ? $this->groups['v'][0] ?? null : -1;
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
    $functions['11049ad7319f2278'] = function (stdClass $record) : mixed {
        $encoded = json_encode(Utf8::repair(self::string(self::sliceValue($this->field('text', $record), (self::integer($this->groups['v'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['v'][1] ?? null) - self::integer($record->start ?? null)), true))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return substr($encoded, 1, -1);
    };
    $functions['d4ce159fab055a31'] = function (stdClass $record) : mixed {
        $a = $this->groups['cr'][0] ?? null;
        $b = 0;
        return $a !== null && $a >= $b;
    };
    $functions['a65f9fe452aa30f5'] = function (stdClass $record) : mixed {
        return $this->groups['cr'][0] ?? null;
    };
    $functions['eb239224aa0fa818'] = function (stdClass $record) : mixed {
        return $this->groups['cr'][1] ?? null;
    };
    $functions['fa7cf3bd7105d33a'] = function (stdClass $record) : mixed {
        $encoded = json_encode(Utf8::repair(self::string(self::sliceValue($this->field('text', $record), (self::integer($this->groups['cr'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['cr'][1] ?? null) - self::integer($record->start ?? null)), true))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return substr($encoded, 1, -1);
    };

    return $functions;
};