<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['1ce69998680fe2c5'] = function (stdClass $record) : mixed {
        return $this->field('item.ancestor_ids.1', $record);
    };
    $functions['6d430d8cf75baab6'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'table_row',
  ),
  'key' => 
  array (
    'f' => 'item.ancestor_ids.1',
  ),
  'value' => 
  array (
    'f' => 'ancestor_ids.1',
  ),
  'field' => 'ancestor_ids.0',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.1', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['ea37ff847f8e26c0'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'table_row',
  ),
  'key' => 
  array (
    'f' => 'item.ancestor_ids.1',
  ),
  'value' => 
  array (
    'f' => 'ancestor_ids.1',
  ),
  'field' => 'node.children',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('ancestor_ids.1', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['62f272fe531d9142'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->simpleRelatedField($record, 'item', 'raw_body');
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:%%|\\+[ \\t|]*$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'item.raw_body',
), $record));
        return true;
    };
    $functions['4e5c949b26f29fba'] = function (stdClass $record) : mixed {
        return !self::truthy($this->generatedRuleCache['block markdown-table-separator-row']['62f272fe531d9142']($record));
    };
    $functions['55a5bdbbb4c83c0d'] = function (stdClass $record) : mixed {
        return $this->simpleRelatedField($record, 'line', 'start');
    };
    $functions['344bd67287815ca7'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => 
  array (
    'not' => 
    array (
      'matches' => 
      array (
        0 => 
        array (
          'f' => 'item.raw_body',
        ),
        1 => '^(?:%%|\\+[ \\t|]*$)',
      ),
    ),
  ),
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'f' => 'line.start',
  ),
  'field' => 'raw_body',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) : mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) : mixed {
        return $record->end ?? null;
    };

    return $functions;
};