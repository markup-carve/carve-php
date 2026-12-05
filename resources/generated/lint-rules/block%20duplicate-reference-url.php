<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['da7843fded97731a'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('item.node.href', $record);
    };
    $functions['8d67c6d51c5cf6ff'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'link_reference_definition',
  ),
  'key' => 
  array (
    'f' => 'item.node.href',
  ),
  'value' => 
  array (
    'f' => 'node.href',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('node.href', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['be1daf90b4aac7ee'] = function (stdClass $record) use (&$functions): mixed {
        $a = $functions['8d67c6d51c5cf6ff']($record);
        $b = $record->start ?? null;
        return $a !== null && $b !== null && $a < $b;
    };

    return $functions;
};