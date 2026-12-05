<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['cef6a965c1890a93'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('line_body', $record);
    };
    $functions['ab86c22a237d183a'] = function (stdClass $record) use (&$functions): mixed {
        $list = $this->field('ancestors', $record);
        if (!is_array($list)) {
            return 0;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if ((($copy->item ?? null) === ('blockquote'))) {
                $found++;
            }
        }

        return $found;
    };
    $functions['e92509f0c1fa70a8'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreColumn(array (
  0 => 
  array (
    'v' => 'line_body',
  ),
  1 => 
  array (
    'count' => 
    array (
      'in' => 'ancestors',
      'where' => 
      array (
        'eq' => 
        array (
          0 => 
          array (
            'f' => 'item',
          ),
          1 => 'blockquote',
        ),
      ),
    ),
  ),
), $record, 'column');
    };
    $functions['f931c5f06c02db8a'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(self::compareValue('lt', $this->variable('line_start', $record), $record->end ?? null)) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('gt', $functions['e92509f0c1fa70a8']($record), $this->field('mark_column', $record))) === false) {
            return false;
        }
        return true;
    };
    $functions['30936913979b79ed'] = function (stdClass $record) use (&$functions): mixed {
        return !self::truthy(self::startsValue($this->simpleRelatedField($record, 'item', 'raw_body'), '%%'));
    };
    $functions['01e53e0af86f53d0'] = function (stdClass $record) use (&$functions): mixed {
        return $record->opener_start ?? null;
    };
    $functions['72f4ef05e598b772'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => 
  array (
    'not' => 
    array (
      'starts' => 
      array (
        0 => 
        array (
          'f' => 'item.raw_body',
        ),
        1 => '%%',
      ),
    ),
  ),
  'value' => true,
  'after' => true,
  'from' => 
  array (
    'f' => 'opener_start',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['590429afa5767043'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => 
  array (
    'not' => 
    array (
      'starts' => 
      array (
        0 => 
        array (
          'f' => 'item.raw_body',
        ),
        1 => '%%',
      ),
    ),
  ),
  'value' => true,
  'after' => true,
  'from' => 
  array (
    'f' => 'opener_start',
  ),
  'field' => 'end',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['ebcea2d5293b1dae'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => 
  array (
    'not' => 
    array (
      'starts' => 
      array (
        0 => 
        array (
          'f' => 'item.raw_body',
        ),
        1 => '%%',
      ),
    ),
  ),
  'value' => true,
  'after' => true,
  'from' => 
  array (
    'f' => 'opener_start',
  ),
  'field' => 'body_start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };

    return $functions;
};