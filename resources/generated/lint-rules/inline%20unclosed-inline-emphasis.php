<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['591e69514a897792'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('[*/]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['fc734fa9bcd237d0'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->leaf ?? null) === ('paragraph'))) === false) {
            return false;
        }
        if (self::truthy($functions['591e69514a897792']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };
    $functions['f42d89785647b8fa'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'before' => true,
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
    $functions['c817749ee8bf1104'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'f' => 'end',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['bcbe31fe9085f100'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'f' => 'end',
  ),
  'field' => 'leaf_start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['950ad06634d8f0ae'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->start ?? null;
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($record->start ?? null);
        $sum += self::integer(1);
        return $sum;
    };
    $functions['021921bddc5f8bce'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'add' => 
    array (
      0 => 
      array (
        'f' => 'start',
      ),
      1 => 1,
    ),
  ),
  'field' => 'body_start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };

    return $functions;
};