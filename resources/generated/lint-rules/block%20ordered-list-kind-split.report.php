<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['bf71ac3a0fd78c5c'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('item.ancestor_ids.0', $record);
    };
    $functions['32884b8b2ed07efa'] = function (stdClass $record) use (&$functions): mixed {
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
    'f' => 'item.ancestor_ids.0',
  ),
  'value' => 
  array (
    'f' => 'ancestor_ids.0',
  ),
  'after' => true,
  'field' => 'index',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.0', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['db6db77e35773aef'] = function (stdClass $record) use (&$functions): mixed {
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
    'f' => 'item.ancestor_ids.0',
  ),
  'value' => 
  array (
    'f' => 'ancestor_ids.0',
  ),
  'after' => true,
  'field' => 'node.marker.style',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.0', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['4adb4e1f9e4ed8ad'] = function (stdClass $record) use (&$functions): mixed {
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
    'f' => 'item.ancestor_ids.0',
  ),
  'value' => 
  array (
    'f' => 'ancestor_ids.0',
  ),
  'after' => true,
  'field' => 'line.number',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.0', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };

    return $functions;
};