<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['ae07ac6732aea14f'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\s*\\|(?:[ \\t]*:?-+:?[ \\t]*\\|)+(?:[ \\t]*(?:\\{[ \\t]*(?:[#.][A-Za-z0-9_-]+|:(?:[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*)?|[A-Za-z_][A-Za-z0-9_-]*(?:=(?:"[^"\\\\]*(?:\\\\.[^"\\\\]*)*"|\'[^\'\\\\]*(?:\\\\.[^\'\\\\]*)*\\\'|[^ \\t"\'\\\\|}]+))?)(?:[ \\t]+(?:[#.][A-Za-z0-9_-]+|:(?:[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*)?|[A-Za-z_][A-Za-z0-9_-]*(?:=(?:"[^"\\\\]*(?:\\\\.[^"\\\\]*)*"|\'[^\'\\\\]*(?:\\\\.[^\'\\\\]*)*\\\'|[^ \\t"\'\\\\|}]+))?))*[ \\t]*\\})+)?\\s*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['08907e2e5fd4dcdb'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\s*\\|(?:[ \\t]*:?---+:?[ \\t]*\\|)+(?:[ \\t]*(?:\\{[ \\t]*(?:[#.][A-Za-z0-9_-]+|:(?:[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*)?|[A-Za-z_][A-Za-z0-9_-]*(?:=(?:"[^"\\\\]*(?:\\\\.[^"\\\\]*)*"|\'[^\'\\\\]*(?:\\\\.[^\'\\\\]*)*\\\'|[^ \\t"\'\\\\|}]+))?)(?:[ \\t]+(?:[#.][A-Za-z0-9_-]+|:(?:[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*)?|[A-Za-z_][A-Za-z0-9_-]*(?:=(?:"[^"\\\\]*(?:\\\\.[^"\\\\]*)*"|\'[^\'\\\\]*(?:\\\\.[^\'\\\\]*)*\\\'|[^ \\t"\'\\\\|}]+))?))*[ \\t]*\\})+)?\\s*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['adba73658bc94b89'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->variable('first_source', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[^|+]*\\|(?:[ \\t]*:?-+:?[ \\t]*\\|)+(?:[ \\t]*(?:\\{[ \\t]*(?:[#.][A-Za-z0-9_-]+|:(?:[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*)?|[A-Za-z_][A-Za-z0-9_-]*(?:=(?:"[^"\\\\]*(?:\\\\.[^"\\\\]*)*"|\'[^\'\\\\]*(?:\\\\.[^\'\\\\]*)*\\\'|[^ \\t"\'\\\\|}]+))?)(?:[ \\t]+(?:[#.][A-Za-z0-9_-]+|:(?:[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*)?|[A-Za-z_][A-Za-z0-9_-]*(?:=(?:"[^"\\\\]*(?:\\\\.[^"\\\\]*)*"|\'[^\'\\\\]*(?:\\\\.[^\'\\\\]*)*\\\'|[^ \\t"\'\\\\|}]+))?))*[ \\t]*\\})+)?(?:[ \\t]+%%[^|]*)?$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'v' => 'first_source',
), $record));
        return true;
    };
    $functions['51b04386d42b8d67'] = function (stdClass $record) : mixed {
        $list = $this->variable('first_cells', $record);
        if (!is_array($list)) {
            return false;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if ((!self::truthy($this->field('item.children.0.children.0', $copy) !== null))) {
                return true;
            }
        }

        return false;
    };
    $functions['1d624e79d1bab521'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->row_index ?? null) === (1))) === false) {
            return false;
        }
        if (self::truthy($this->field('line.table_above', $record) !== null) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block deprecated-separator-row']['ae07ac6732aea14f']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['block deprecated-separator-row']['08907e2e5fd4dcdb']($record)))) === false) {
            return false;
        }
        if (self::truthy((($this->variable('first_group', $record)) === ($this->field('ancestor_ids.0', $record)))) === false) {
            return false;
        }
        if (self::truthy((self::truthy((!self::truthy($this->generatedRuleCache['block deprecated-separator-row']['adba73658bc94b89']($record)))) || self::truthy($this->generatedRuleCache['block deprecated-separator-row']['51b04386d42b8d67']($record)))) === false) {
            return false;
        }
        return true;
    };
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
        return !self::truthy($this->generatedRuleCache['block deprecated-separator-row']['62f272fe531d9142']($record));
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

    return $functions;
};