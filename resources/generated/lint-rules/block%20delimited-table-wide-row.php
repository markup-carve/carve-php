<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['76bae9b227c91030'] = function (stdClass $record) : mixed {
        $list = $this->field('item.children', $record);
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
    $functions['9c5e4577a19950fa'] = function (stdClass $record) : mixed {
        $list = $this->field('item.children', $record);
        if (!is_array($list)) {
            return false;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if (self::compareValue('gt', $this->generatedRuleCache['block delimited-table-wide-row']['76bae9b227c91030']($copy), $this->variable('width', $copy))) {
                return true;
            }
        }

        return false;
    };
    $functions['bba2aee8f7638f38'] = function (stdClass $record) : mixed {
        $list = $this->field('node.children', $record);
        if (!is_array($list)) {
            return false;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if ($this->generatedRuleCache['block delimited-table-wide-row']['9c5e4577a19950fa']($copy)) {
                return true;
            }
        }

        return false;
    };
    $functions['a64093deb5fbc624'] = function (stdClass $record) : mixed {
        if (self::truthy(in_array($record->source_format ?? null, self::set(array (
  0 => 'csv',
  1 => 'tsv',
)), true)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block delimited-table-wide-row']['bba2aee8f7638f38']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['fdae82cdae8d42cf'] = function (stdClass $record) : mixed {
        return $this->field('node.children', $record);
    };
    $functions['dd6ec9958223f146'] = function (stdClass $record) : mixed {
        return $this->field('item.children.0', $record) !== null;
    };
    $functions['d9eba03ec3a19e18'] = function (stdClass $record) : mixed {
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
    $functions['daedc3aaa40f5a29'] = function (stdClass $record) : mixed {
        $list = $this->generatedRuleCache['block delimited-table-wide-row']['d9eba03ec3a19e18']($record);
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

    return $functions;
};