<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['83cfafebc65c35d3'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(in_array($this->simpleRelatedField($record, 'parent', 'type'), self::set(array (
  0 => 'table_body',
  1 => 'table_foot',
  2 => 'table_head',
)), true)) === false) {
            return false;
        }
        if (self::truthy((self::truthy((self::truthy((($this->variable('head_start', $record)) !== ($record->start ?? null))) && self::truthy(((self::lengthValue($this->field('node.children', $record))) !== (self::lengthValue($this->variable('head_cells', $record))))))) || self::truthy((self::truthy((!self::truthy($this->field('node.pos', $record) !== null))) && self::truthy(self::compareValue('ge', $this->variable('first_formed', $record), 0)))))) === false) {
            return false;
        }
        return true;
    };
    $functions['6ea26c85629ee36d'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy(in_array($this->field('item.parent.type', $record), self::set(array (
  0 => 'table_body',
  1 => 'table_foot',
  2 => 'table_head',
)), true)) ? $this->field('item.ancestor_ids.1', $record) : '';
    };
    $functions['abd2be539c227a5a'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('item.parent.type', $record);
        $b = array (
  0 => 'table_body',
  1 => 'table_foot',
  2 => 'table_head',
);
        return in_array($a, self::set($b), true);
    };
    $functions['1ce69998680fe2c5'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('item.ancestor_ids.1', $record);
    };
    $functions['80f2d6b4e53857cc'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'table_row',
  ),
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'in' => 
        array (
          0 => 
          array (
            'f' => 'item.parent.type',
          ),
          1 => 
          array (
            0 => 'table_body',
            1 => 'table_foot',
            2 => 'table_head',
          ),
        ),
      ),
      1 => 
      array (
        'f' => 'item.ancestor_ids.1',
      ),
      2 => '',
    ),
  ),
  'value' => 
  array (
    'f' => 'ancestor_ids.1',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.1', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['88f63b792d566299'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'table_row',
  ),
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'in' => 
        array (
          0 => 
          array (
            'f' => 'item.parent.type',
          ),
          1 => 
          array (
            0 => 'table_body',
            1 => 'table_foot',
            2 => 'table_head',
          ),
        ),
      ),
      1 => 
      array (
        'f' => 'item.ancestor_ids.1',
      ),
      2 => '',
    ),
  ),
  'value' => 
  array (
    'f' => 'ancestor_ids.1',
  ),
  'field' => 'node.children',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.1', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['738f71331416003e'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy(self::compareValue('gt', $this->field('item.line.number', $record), $this->simpleRelatedField($record, 'line', 'number'))) ? $this->field('item.ancestor_ids.0', $record) : false;
    };
    $functions['64a7094758ed3c72'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('item.line.number', $record);
        $b = $this->simpleRelatedField($record, 'line', 'number');
        return $a !== null && $b !== null && $a > $b;
    };
    $functions['bf71ac3a0fd78c5c'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('item.ancestor_ids.0', $record);
    };
    $functions['227f4bf0594eb253'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'table_cell',
  ),
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'gt' => 
        array (
          0 => 
          array (
            'f' => 'item.line.number',
          ),
          1 => 
          array (
            'f' => 'line.number',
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
    'f' => 'identity',
  ),
  'field' => 'index',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $itemRecord->identity ?? null;
        return $this->lookup($expr, $record, $site, $valueOf);
    };

    return $functions;
};