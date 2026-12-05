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
    $functions['a75d09fadb43d3d5'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(self::compareValue('ge', $record->index ?? null, 1)) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('lt', $this->field('layout.markerColumn', $record), $this->variable('previous', $record))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('gt', $this->field('layout.markerColumn', $record), $this->variable('outer', $record))) === false) {
            return false;
        }
        return true;
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };
    $functions['e9e006feb72b9806'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('layout.markerColumn', $record);
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->field('layout.markerColumn', $record));
        $sum += self::integer(1);
        return $sum;
    };
    $functions['7c9f5aeae855c2ee'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->variable('previous', $record);
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->variable('previous', $record));
        $sum += self::integer(1);
        return $sum;
    };
    $functions['feb1ef3f8b7b112c'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->variable('outer', $record);
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->variable('outer', $record));
        $sum += self::integer(1);
        return $sum;
    };
    $functions['b75d2f8d3fd4b6ec'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->index ?? null) === (0))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('ge', $this->variable('list_index', $record), 1)) === false) {
            return false;
        }
        if (self::truthy(in_array($this->variable('list_prev', $record), self::set(array (
  0 => 'list',
  1 => 'paragraph',
)), true)) === false) {
            return false;
        }
        if (self::truthy((self::truthy((!self::truthy(self::compareValue('ge', $this->variable('closer_index', $record), 0)))) || self::truthy(self::compareValue('lt', $this->variable('closer_index', $record), $this->variable('prev_index', $record))))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('lt', $this->variable('outer', $record), $this->field('layout.markerColumn', $record))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('lt', $this->field('layout.markerColumn', $record), $this->variable('deeper', $record))) === false) {
            return false;
        }
        return true;
    };
    $functions['9ac26b820c24f6e3'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->variable('deeper', $record);
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->variable('deeper', $record));
        $sum += self::integer(1);
        return $sum;
    };

    return $functions;
};