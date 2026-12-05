<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['4e7d46574dd4e113'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->variable('outer', $record);
        $b = 0;
        return $a !== null && $a >= $b;
    };
    $functions['bf71ac3a0fd78c5c'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('item.ancestor_ids.0', $record);
    };
    $functions['ecd7e2cf46a6d587'] = function (stdClass $record) use (&$functions): mixed {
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
    $functions['4b334045c3d9bcaa'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'item', 'identity');
    };
    $functions['d6402693b67785f9'] = function (stdClass $record) use (&$functions): mixed {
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
    $functions['df7e40c8bfd7b248'] = function (stdClass $record) use (&$functions): mixed {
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
  'field' => 'index',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.0', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['155ece4d03068640'] = function (stdClass $record) use (&$functions): mixed {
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
  'field' => 'prev_type',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.0', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['1ce69998680fe2c5'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('item.ancestor_ids.1', $record);
    };
    $functions['277ec2c24036e9af'] = function (stdClass $record) use (&$functions): mixed {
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
    'f' => 'item.ancestor_ids.1',
  ),
  'value' => 
  array (
    'f' => 'ancestor_ids.1',
  ),
  'before' => true,
  'field' => 'ancestor_ids.0',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.1', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['aca9b8851fe4c9be'] = function (stdClass $record) use (&$functions): mixed {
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
    'v' => 'prev_list',
  ),
  'field' => 'index',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->variable('prev_list', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['6be02ce05340c894'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy((!self::truthy(in_array($this->simpleRelatedField($record, 'item', 'type'), self::set(array (
  0 => 'list',
  1 => 'paragraph',
)), true)))) ? $this->field('item.ancestor_ids.0', $record) : false;
    };
    $functions['82fbae825e4485cb'] = function (stdClass $record) use (&$functions): mixed {
        return !self::truthy(in_array($this->simpleRelatedField($record, 'item', 'type'), self::set(array (
  0 => 'list',
  1 => 'paragraph',
)), true));
    };
    $functions['bf0d46313cb752e9'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'not' => 
        array (
          'in' => 
          array (
            0 => 
            array (
              'f' => 'item.type',
            ),
            1 => 
            array (
              0 => 'list',
              1 => 'paragraph',
            ),
          ),
        ),
      ),
      1 => 
      array (
        'f' => 'item.ancestor_ids.0',
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'f' => 'ancestor_ids.1',
  ),
  'before' => true,
  'field' => 'index',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.1', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['76f90567a0778bbe'] = function (stdClass $record) use (&$functions): mixed {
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
    'v' => 'prev_list',
  ),
  'field' => 'layout.markerColumn',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->variable('prev_list', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };

    return $functions;
};