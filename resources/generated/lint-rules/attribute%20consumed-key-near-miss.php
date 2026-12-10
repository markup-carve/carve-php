<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['d2f0ea2821852f2f'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->key ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:able|tble|tale|tabe|tabl|.table|t.able|ta.ble|tab.le|tabl.e|table.|.able|t.ble|ta.le|tab.e|tabl.|atble|tbale|talbe|tabel)$', 'i');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'key',
), $record));
        return true;
    };
    $functions['43dc4153986c5aba'] = function (stdClass $record) : mixed {
        if (self::truthy(in_array($this->field('owner.node.syntax', $record), self::set(array (
  0 => 'csv',
  1 => 'tsv',
)), true)) === false) {
            return false;
        }
        if (self::truthy((($record->kind ?? null) === ('key'))) === false) {
            return false;
        }
        if (self::truthy($record->last_key ?? null) === false) {
            return false;
        }
        if (self::truthy((($record->value ?? null) === (''))) === false) {
            return false;
        }
        if (self::truthy((($record->key ?? null) !== ('table'))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['attribute consumed-key-near-miss']['d2f0ea2821852f2f']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};