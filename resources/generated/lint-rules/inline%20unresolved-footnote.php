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
    $functions['aa9ab3f9e33628a3'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((!self::truthy($this->field('node.number', $record) !== null))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::compareValue('ge', $functions['eb6a8520d04e67c8']($record), 0)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};