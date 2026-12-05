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
    $functions['a87916287661d87d'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->leaf ?? null;
        $b = 'definition_term';
        return $a === $b;
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };

    return $functions;
};