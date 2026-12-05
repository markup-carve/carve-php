<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['fdae82cdae8d42cf'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('node.children', $record);
    };
    $functions['dd6ec9958223f146'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('item.children.0', $record) !== null;
    };
    $functions['d9eba03ec3a19e18'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreFind(array (
  'in' => 
  array (
    'f' => 'node.children',
  ),
  'where' => 
  array (
    'has' => 'item.children.0',
  ),
  'field' => 'children.0.children',
), $record, 'find');
    };
    $functions['daedc3aaa40f5a29'] = function (stdClass $record) use (&$functions): mixed {
        $list = $functions['d9eba03ec3a19e18']($record);
        if (!is_array($list)) {
            return 0;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            $found++;
        }

        return $found;
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };

    return $functions;
};