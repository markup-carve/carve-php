<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['bce0b0e3081ad585'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:\\((?:[0-9]+|[A-Za-z]|[ivxlcdm]+|[IVXLCDM]+)\\)|(?:[0-9]+|[A-Za-z]|[ivxlcdm]+|[IVXLCDM]+)[.)])(?:[ \\t]|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['a2576ed832ca5fb0'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->leaf ?? null) === ('paragraph'))) === false) {
            return false;
        }
        if (self::truthy($functions['bce0b0e3081ad585']($record)) === false) {
            return false;
        }
        if (self::truthy((self::truthy($record->leaf_first ?? null) || self::truthy((self::truthy($this->field('lazy', $record)) && self::truthy((self::truthy(self::compareValue('lt', $this->variable('item_index', $record), 0)) || self::truthy(self::compareValue('le', $this->variable('column', $record), $this->variable('item_marker_column', $record))))))))) === false) {
            return false;
        }
        return true;
    };
    $functions['75936b8b5e093fcf'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('ancestors', $record);
    };
    $functions['fe7170c847956f1a'] = function (stdClass $record) use (&$functions): mixed {
        return $this->valueIndexOf(array (
  'index_of' => 
  array (
    0 => 
    array (
      'f' => 'ancestors',
    ),
    1 => 'list_item',
  ),
), $record);
    };
    $functions['4b334045c3d9bcaa'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'item', 'identity');
    };
    $functions['870be992844f7a91'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('ancestor_ids', $record);
    };
    $functions['ab1bab68ea72ea2d'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('item_index', $record);
    };
    $functions['3006cd8f7e3cfad2'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreNth(array (
  0 => 
  array (
    'f' => 'ancestor_ids',
  ),
  1 => 
  array (
    'v' => 'item_index',
  ),
), $record, 'nth');
    };
    $functions['a2c1e15e8cd6adeb'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'list_item',
  ),
  'key' => 
  array (
    'f' => 'item.identity',
  ),
  'value' => 
  array (
    'nth' => 
    array (
      0 => 
      array (
        'f' => 'ancestor_ids',
      ),
      1 => 
      array (
        'v' => 'item_index',
      ),
    ),
  ),
  'field' => 'opener_column',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $functions['3006cd8f7e3cfad2']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['3f4b2dabf4c22852'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy(self::compareValue('ge', $this->variable('item_index', $record), 0)) ? $functions['a2c1e15e8cd6adeb']($record) : -1;
    };
    $functions['102d5790f14b8546'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_start ?? null;
    };
    $functions['7f619c50b69809fa'] = function (stdClass $record) use (&$functions): mixed {
        return $record->quote_depth ?? null;
    };
    $functions['361c8ecb00829f9b'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreColumn(array (
  0 => 
  array (
    'f' => 'body_start',
  ),
  1 => 
  array (
    'f' => 'quote_depth',
  ),
), $record, 'column');
    };

    return $functions;
};