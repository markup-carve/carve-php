<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['2d89181080a21a6a'] = function (stdClass $record) : mixed {
        return self::truthy((!self::truthy(in_array($this->simpleRelatedField($record, 'item', 'type'), self::set(array (
  0 => 'comment',
  1 => 'comment_block',
)), true)))) ? $this->field('item.ancestor_ids.0', $record) : false;
    };
    $functions['e6a198134990690d'] = function (stdClass $record) : mixed {
        return !self::truthy(in_array($this->simpleRelatedField($record, 'item', 'type'), self::set(array (
  0 => 'comment',
  1 => 'comment_block',
)), true));
    };
    $functions['bf71ac3a0fd78c5c'] = function (stdClass $record) : mixed {
        return $this->field('item.ancestor_ids.0', $record);
    };
    $functions['e23a4bbbd310e92c'] = function (stdClass $record) : mixed {
        return $this->simpleRelatedField($record, 'item', 'start');
    };
    $functions['f51ef21a6e9def24'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'not' => 
        array (
          'in' => 
          array (
            0 => 
            array (
              'f' => 'item.type',
            ),
            1 => 
            array (
              0 => 'comment',
              1 => 'comment_block',
            ),
          ),
        ),
      ),
      1 => 
      array (
        'f' => 'item.ancestor_ids.0',
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'f' => 'item.ancestor_ids.0',
  ),
  'after' => true,
  'from' => 
  array (
    'f' => 'item.start',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('item.ancestor_ids.0', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['4b334045c3d9bcaa'] = function (stdClass $record) : mixed {
        return $this->simpleRelatedField($record, 'item', 'identity');
    };
    $functions['14b0a22008dd146c'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'list_item',
  ),
  'key' => 
  array (
    'f' => 'item.identity',
  ),
  'value' => 
  array (
    'f' => 'item.ancestor_ids.0',
  ),
  'field' => 'node.children',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('item.ancestor_ids.0', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['d74762339d7f14dd'] = function (stdClass $record) : mixed {
        $list = $this->generatedRuleCache['block tight-list-item-with-blank-line']['14b0a22008dd146c']($record);
        if (!is_array($list)) {
            return false;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if ((($this->simpleRelatedField($copy, 'item', 'type')) === ('paragraph'))) {
                return true;
            }
        }

        return false;
    };
    $functions['3ab3b2364195dae9'] = function (stdClass $record) : mixed {
        return self::truthy((self::truthy((($this->field('item.parent.type', $record)) === ('list_item'))) && self::truthy(self::compareValue('gt', $this->field('item.layout.blankLinesAfter', $record), 0)) && self::truthy(self::compareValue('ge', $this->generatedRuleCache['block tight-list-item-with-blank-line']['f51ef21a6e9def24']($record), 0)) && self::truthy($this->generatedRuleCache['block tight-list-item-with-blank-line']['d74762339d7f14dd']($record)))) ? $this->field('item.ancestor_ids.1', $record) : false;
    };
    $functions['9f45fdf0fd01fd92'] = function (stdClass $record) : mixed {
        if (self::truthy((($this->field('item.parent.type', $record)) === ('list_item'))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('gt', $this->field('item.layout.blankLinesAfter', $record), 0)) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('ge', $this->generatedRuleCache['block tight-list-item-with-blank-line']['f51ef21a6e9def24']($record), 0)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block tight-list-item-with-blank-line']['d74762339d7f14dd']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['1ce69998680fe2c5'] = function (stdClass $record) : mixed {
        return $this->field('item.ancestor_ids.1', $record);
    };
    $functions['1c7e46d74861eff4'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'all' => 
        array (
          0 => 
          array (
            'eq' => 
            array (
              0 => 
              array (
                'f' => 'item.parent.type',
              ),
              1 => 'list_item',
            ),
          ),
          1 => 
          array (
            'gt' => 
            array (
              0 => 
              array (
                'f' => 'item.layout.blankLinesAfter',
              ),
              1 => 0,
            ),
          ),
          2 => 
          array (
            'ge' => 
            array (
              0 => 
              array (
                'lookup' => 
                array (
                  'over' => 'block',
                  'key' => 
                  array (
                    'if' => 
                    array (
                      0 => 
                      array (
                        'not' => 
                        array (
                          'in' => 
                          array (
                            0 => 
                            array (
                              'f' => 'item.type',
                            ),
                            1 => 
                            array (
                              0 => 'comment',
                              1 => 'comment_block',
                            ),
                          ),
                        ),
                      ),
                      1 => 
                      array (
                        'f' => 'item.ancestor_ids.0',
                      ),
                      2 => false,
                    ),
                  ),
                  'value' => 
                  array (
                    'f' => 'item.ancestor_ids.0',
                  ),
                  'after' => true,
                  'from' => 
                  array (
                    'f' => 'item.start',
                  ),
                  'field' => 'start',
                ),
              ),
              1 => 0,
            ),
          ),
          3 => 
          array (
            'some' => 
            array (
              'in' => 
              array (
                'lookup' => 
                array (
                  'over' => 'block',
                  'types' => 
                  array (
                    0 => 'list_item',
                  ),
                  'key' => 
                  array (
                    'f' => 'item.identity',
                  ),
                  'value' => 
                  array (
                    'f' => 'item.ancestor_ids.0',
                  ),
                  'field' => 'node.children',
                ),
              ),
              'where' => 
              array (
                'eq' => 
                array (
                  0 => 
                  array (
                    'f' => 'item.type',
                  ),
                  1 => 'paragraph',
                ),
              ),
            ),
          ),
        ),
      ),
      1 => 
      array (
        'f' => 'item.ancestor_ids.1',
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'f' => 'identity',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $itemRecord->identity ?? null;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['5bfdc3a0cb25cc35'] = function (stdClass $record) : mixed {
        if (self::truthy((($this->field('node.spacing', $record)) === ('tight'))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('ge', $this->generatedRuleCache['block tight-list-item-with-blank-line']['1c7e46d74861eff4']($record), 0)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};