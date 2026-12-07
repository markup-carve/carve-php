<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['8173b4dc39e75d94'] = function (stdClass $record) : mixed {
        return $this->field('item.node.key', $record);
    };
    $functions['0380db4593b0450a'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'inline',
  'types' => 
  array (
    0 => 'image',
    1 => 'link',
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
    $functions['470ec8ae1181cbed'] = function (stdClass $record) : mixed {
        return !self::truthy(self::compareValue('ge', $this->generatedRuleCache['block unused-link-reference-definition']['0380db4593b0450a']($record), 0));
    };

    return $functions;
};