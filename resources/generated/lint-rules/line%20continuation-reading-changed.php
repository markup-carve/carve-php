<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['42eeab22a6d73bcb'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((self::truthy((($record->leaf ?? null) === ('definition_term'))) && self::truthy((!self::truthy($record->leaf_first ?? null))) && self::truthy((($this->variable('term_next', $record)) === ($record->start ?? null))))) === true) {
            return true;
        }
        if (self::truthy((self::truthy((($this->simpleRelatedField($record, 'prev', 'leaf')) === ('caption'))) && self::truthy((!self::truthy((($this->simpleRelatedField($record, 'prev', 'leaf_id')) === ($record->leaf_id ?? null))))) && self::truthy((!self::truthy($record->blank ?? null))) && self::truthy((($this->field('quote_marks', $record)) === ($this->field('prev.quote_marks', $record)))) && self::truthy((self::truthy(in_array($record->shape ?? null, self::set(array (
  0 => 'block_image',
  1 => 'bullet',
  2 => 'description',
  3 => 'display_math',
  4 => 'ordered',
  5 => 'text',
)), true)) || self::truthy((self::truthy((($record->shape ?? null) === ('heading'))) && self::truthy(self::startsValue($record->body ?? null, '=')))))))) === true) {
            return true;
        }
        return false;
    };
    $functions['30936913979b79ed'] = function (stdClass $record) use (&$functions): mixed {
        return !self::truthy(self::startsValue($this->simpleRelatedField($record, 'item', 'raw_body'), '%%'));
    };
    $functions['1c46f2be5387da65'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('leaf_head.end', $record);
    };
    $functions['5af49e732c825f30'] = function (stdClass $record) use (&$functions): mixed {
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
    'f' => 'leaf_head.end',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };

    return $functions;
};