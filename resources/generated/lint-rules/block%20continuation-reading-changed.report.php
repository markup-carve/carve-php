<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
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
    $functions['8576536bc006aa37'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('line_start', $record);
    };
    $functions['c7346ec62204a46f'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('line_end', $record);
    };

    return $functions;
};