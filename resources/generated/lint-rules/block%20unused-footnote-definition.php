<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['8173b4dc39e75d94'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('item.node.key', $record);
    };
    $functions['eb6a8520d04e67c8'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'footnote',
  ),
  'key' => 
  array (
    'f' => 'item.node.key',
  ),
  'value' => 
  array (
    'f' => 'node.key',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('node.key', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['fd15f4eadcaa84d1'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'inline',
  'types' => 
  array (
    0 => 'footnote_ref',
  ),
  'key' => 
  array (
    'f' => 'item.node.key',
  ),
  'value' => 
  array (
    'f' => 'node.key',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('node.key', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['33e0873b1f7dbc94'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->start ?? null) === ($functions['eb6a8520d04e67c8']($record)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::compareValue('ge', $functions['fd15f4eadcaa84d1']($record), 0)))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('ge', $this->variable('at', $record), 0)) === false) {
            return false;
        }
        return true;
    };
    $functions['f47f84805dad6fe6'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('text', $record);
    };
    $functions['64401c30b4863e10'] = function (stdClass $record) use (&$functions): mixed {
        return self::string('[^') . self::string($this->field('node.key', $record)) . self::string(']');
    };
    $functions['8d2e8c84f134f4e3'] = function (stdClass $record) use (&$functions): mixed {
        return $this->valueIndexOf(array (
  'index_of' => 
  array (
    0 => 
    array (
      'f' => 'text',
    ),
    1 => 
    array (
      'concat' => 
      array (
        0 => '[^',
        1 => 
        array (
          'f' => 'node.key',
        ),
        2 => ']',
      ),
    ),
  ),
), $record);
    };

    return $functions;
};