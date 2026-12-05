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
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };
    $functions['e87908e70255ac53'] = function (stdClass $record) use (&$functions): mixed {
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
    'f' => 'end',
  ),
  'field' => 'text',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['e48a253403feb007'] = function (stdClass $record) use (&$functions): mixed {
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
    'f' => 'end',
  ),
  'field' => 'raw_body',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['d506e8ccc7841ffa'] = function (stdClass $record) use (&$functions): mixed {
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
    'f' => 'end',
  ),
  'field' => 'body_start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['688ddc5eec2d2e0c'] = function (stdClass $record) use (&$functions): mixed {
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
    'f' => 'end',
  ),
  'field' => 'body_end',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['519cda1d08f47b6e'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('next_body', $record);
    };
    $functions['fef42d752ba6a460'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('next_end', $record);
    };

    return $functions;
};