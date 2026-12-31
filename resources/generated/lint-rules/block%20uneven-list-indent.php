<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['488d431616663f3e'] = function (stdClass $record) : mixed {
        if (self::truthy(self::compareValue('ge', $record->index ?? null, 1)) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('lt', $this->field('layout.markerColumn', $record), $this->variable('previous', $record))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('gt', $this->variable('previous', $record), $this->variable('footnote', $record))) === false) {
            return false;
        }
        if (self::truthy((self::truthy((!self::truthy(self::compareValue('ge', $this->variable('outer', $record), 0)))) || self::truthy(self::compareValue('le', $this->field('layout.markerColumn', $record), $this->variable('outer', $record))))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy(self::compareValue('ge', $record->index ?? null, 1)) && self::truthy((($this->variable('kind', $record)) === ('ordered'))) && self::truthy(self::compareValue('gt', $this->variable('first_marker', $record), $this->field('layout.markerColumn', $record))) && self::truthy((((self::integer($this->variable('first_marker', $record)) - self::integer($this->field('layout.markerColumn', $record)))) === ((self::integer($this->fieldLength('layout.markerRaw', $record)) - self::integer(self::lengthValue($this->variable('first_raw', $record))))))))))) === false) {
            return false;
        }
        return true;
    };
    $functions['bf71ac3a0fd78c5c'] = function (stdClass $record) : mixed {
        return $this->field('item.ancestor_ids.0', $record);
    };
    $functions['1570d5cf6dfc22c6'] = function (stdClass $record) : mixed {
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
  'before' => true,
  'field' => 'layout.markerColumn',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.0', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['4b334045c3d9bcaa'] = function (stdClass $record) : mixed {
        return $this->simpleRelatedField($record, 'item', 'identity');
    };
    $functions['d6402693b67785f9'] = function (stdClass $record) : mixed {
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
    'f' => 'ancestor_ids.1',
  ),
  'field' => 'layout.markerColumn',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.1', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['dffebac50d09cdf2'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'footnote',
  ),
  'before' => true,
  'field' => 'layout.contentColumn',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= null;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['fda654e07bbc2349'] = function (stdClass $record) : mixed {
        return self::truthy(self::containsValue($this->field('ancestors', $record), 'footnote')) ? $this->generatedRuleCache['block uneven-list-indent']['dffebac50d09cdf2']($record) : 0;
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