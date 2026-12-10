<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['64ecc69d965aa4f7'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->value ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[0-9]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'value',
), $record));
        return true;
    };
    $functions['98a3f571e3c3ba51'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->kind ?? null) === ('key'))) === false) {
            return false;
        }
        if (self::truthy(in_array($record->key ?? null, self::set(array (
  0 => 'aligns',
  1 => 'valigns',
  2 => 'widths',
  3 => 'header-rows',
  4 => 'footer-rows',
  5 => 'body-rows',
  6 => 'body-header-rows',
  7 => 'body-header-cols',
)), true)) === false) {
            return false;
        }
        if (self::truthy($record->kept ?? null) === false) {
            return false;
        }
        if (self::truthy($record->last_key ?? null) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy((($this->simpleRelatedField($record, 'owner', 'format')) === ('pipe'))) && self::truthy((($record->key ?? null) === ('header-rows'))) && self::truthy($this->generatedRuleCache['attribute table-attribute-invalid']['64ecc69d965aa4f7']($record)))))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};