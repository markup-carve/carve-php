<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['07fb58553bd95387'] = function (stdClass $record) : mixed {
        if (self::truthy(self::compareValue('ge', $record->index ?? null, 1)) === false) {
            return false;
        }
        if (self::truthy((($this->variable('kind', $record)) === ('ordered'))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('gt', $this->variable('first_marker', $record), $this->field('layout.markerColumn', $record))) === false) {
            return false;
        }
        if (self::truthy((((self::integer($this->variable('first_marker', $record)) - self::integer($this->field('layout.markerColumn', $record)))) === ((self::integer($this->fieldLength('layout.markerRaw', $record)) - self::integer(self::lengthValue($this->variable('first_raw', $record))))))) === false) {
            return false;
        }
        return true;
    };
    $functions['4b334045c3d9bcaa'] = function (stdClass $record) : mixed {
        return $this->simpleRelatedField($record, 'item', 'identity');
    };
    $functions['c8ed11f928c1b8a7'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'list',
  ),
  'key' => 
  array (
    'f' => 'item.identity',
  ),
  'value' => 
  array (
    'f' => 'ancestor_ids.0',
  ),
  'field' => 'node.marker.kind',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.0', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['bf71ac3a0fd78c5c'] = function (stdClass $record) : mixed {
        return $this->field('item.ancestor_ids.0', $record);
    };
    $functions['ecd7e2cf46a6d587'] = function (stdClass $record) : mixed {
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
    'f' => 'item.ancestor_ids.0',
  ),
  'value' => 
  array (
    'f' => 'ancestor_ids.0',
  ),
  'field' => 'layout.markerColumn',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.0', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['b6bcbfd2736e76a9'] = function (stdClass $record) : mixed {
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
    'f' => 'item.ancestor_ids.0',
  ),
  'value' => 
  array (
    'f' => 'ancestor_ids.0',
  ),
  'field' => 'layout.markerRaw',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.0', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };

    return $functions;
};