<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['270526cd2170cfc2'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->index ?? null;
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($record->index ?? null);
        $sum += self::integer(1);
        return $sum;
    };
    $functions['a2d8e2a897a6d708'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\s*[ivxlcdmIVXLCDM][.)]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['4a56e8d22e6c154a'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(in_array($this->simpleRelatedField($record, 'parent', 'type'), self::set(array (
  0 => 'admonition',
  1 => 'block_quote',
  2 => 'div',
  3 => 'document',
  4 => 'footnote',
  5 => 'list_item',
)), true)) === false) {
            return false;
        }
        if (self::truthy(((self::lengthValue($this->field('node.children', $record))) === (1))) === false) {
            return false;
        }
        if (self::truthy((($this->variable('next_index', $record)) === ($functions['270526cd2170cfc2']($record)))) === false) {
            return false;
        }
        if (self::truthy((self::truthy((self::truthy((($this->field('node.marker.style', $record)) === ('i'))) && self::truthy((($this->variable('next_style', $record)) === ('a'))))) || self::truthy((self::truthy((($this->field('node.marker.style', $record)) === ('a'))) && self::truthy((($this->variable('next_style', $record)) === ('i'))))) || self::truthy((self::truthy((($this->field('node.marker.style', $record)) === ('I'))) && self::truthy((($this->variable('next_style', $record)) === ('A'))))) || self::truthy((self::truthy((($this->field('node.marker.style', $record)) === ('A'))) && self::truthy((($this->variable('next_style', $record)) === ('I'))))))) === false) {
            return false;
        }
        if (self::truthy($functions['a2d8e2a897a6d708']($record)) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('lt', (self::integer($this->variable('next_line', $record)) - self::integer($this->simpleRelatedField($record, 'last_line', 'number'))), 4)) === false) {
            return false;
        }
        return true;
    };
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

    return $functions;
};