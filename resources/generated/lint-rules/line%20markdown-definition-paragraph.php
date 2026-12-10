<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['0dbcddb1031bb5cd'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^:[ \\t].', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['f2b783d70c646139'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[ \\t]*>', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['55c7db4e805680ea'] = function (stdClass $record) : mixed {
        return $this->field('item.line.number', $record);
    };
    $functions['e50be2a10fa99e25'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'definition_description',
  ),
  'key' => 
  array (
    'f' => 'item.line.number',
  ),
  'value' => 
  array (
    'f' => 'number',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $itemRecord->number ?? null;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['0ccf6d09ba6a9a51'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->variable('content', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^::?(?:[ \\t]|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'v' => 'content',
), $record));
        return true;
    };
    $functions['a07560f6c0736b0c'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->leaf ?? null) === ('paragraph'))) === false) {
            return false;
        }
        if (self::truthy((($this->simpleRelatedField($record, 'prev', 'leaf_id')) === ($record->leaf_id ?? null))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line markdown-definition-paragraph']['0dbcddb1031bb5cd']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::startsValue($this->simpleRelatedField($record, 'prev', 'body'), ':: ')))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy((!self::truthy((self::truthy((($this->variable('depth', $record)) === (0))) && self::truthy($this->generatedRuleCache['line markdown-definition-paragraph']['f2b783d70c646139']($record)))))) && self::truthy((!self::truthy(self::compareValue('ge', $this->generatedRuleCache['line markdown-definition-paragraph']['e50be2a10fa99e25']($record), 0)))) && self::truthy($this->generatedRuleCache['line markdown-definition-paragraph']['0ccf6d09ba6a9a51']($record)) && self::truthy((!self::truthy((self::truthy((($record->leaf ?? null) === ('definition_term'))) && self::truthy($record->leaf_first ?? null))))) && self::truthy(self::compareValue('gt', $this->variable('host_column', $record), $this->variable('column', $record))))))) === false) {
            return false;
        }
        return true;
    };
    $functions['3a95bddfe6c5c1d7'] = function (stdClass $record) : mixed {
        return self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'caption',
  1 => 'definition_term',
  2 => 'heading',
  3 => 'line',
  4 => 'paragraph',
  5 => 'table_cell',
  6 => 'table_row',
)), true)) ? $record->quote_depth ?? null : 0;
    };
    $functions['86b355144ac99590'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[ \\t]*(?:> [ \\t]*)*(?<c>.*?)[ \\t]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['be4b767ce037a5e5'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['line markdown-definition-paragraph']['86b355144ac99590']($record)) ? self::sliceValue($this->field('text', $record), (self::integer($this->groups['c'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['c'][1] ?? null) - self::integer($record->start ?? null)), true) : '';
    };
    $functions['a2f4aaf262484b5d'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['line markdown-definition-paragraph']['86b355144ac99590']($record)) ? $this->groups['c'][0] ?? null : $record->start ?? null;
    };
    $functions['9369dd16ce209694'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('item.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('\\S', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'item.text',
), $record));
        return true;
    };
    $functions['ee091ddcc72dccb8'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['line markdown-definition-paragraph']['9369dd16ce209694']($record)) ? (self::truthy(in_array($this->simpleRelatedField($record, 'item', 'leaf'), self::set(array (
  0 => 'caption',
  1 => 'definition_term',
  2 => 'heading',
  3 => 'line',
  4 => 'paragraph',
  5 => 'table_cell',
  6 => 'table_row',
)), true)) ? $this->simpleRelatedField($record, 'item', 'quote_depth') : 0) : false;
    };
    $functions['ce8436a73a3f3bea'] = function (stdClass $record) : mixed {
        return self::truthy(in_array($this->simpleRelatedField($record, 'item', 'leaf'), self::set(array (
  0 => 'caption',
  1 => 'definition_term',
  2 => 'heading',
  3 => 'line',
  4 => 'paragraph',
  5 => 'table_cell',
  6 => 'table_row',
)), true)) ? $this->simpleRelatedField($record, 'item', 'quote_depth') : 0;
    };
    $functions['6ec71b8d4679b4cf'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'matches' => 
        array (
          0 => 
          array (
            'f' => 'item.text',
          ),
          1 => '\\S',
        ),
      ),
      1 => 
      array (
        'if' => 
        array (
          0 => 
          array (
            'in' => 
            array (
              0 => 
              array (
                'f' => 'item.leaf',
              ),
              1 => 
              array (
                0 => 'caption',
                1 => 'definition_term',
                2 => 'heading',
                3 => 'line',
                4 => 'paragraph',
                5 => 'table_cell',
                6 => 'table_row',
              ),
            ),
          ),
          1 => 
          array (
            'f' => 'item.quote_depth',
          ),
          2 => 0,
        ),
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'v' => 'depth',
  ),
  'before' => true,
  'field' => 'ancestors',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->variable('depth', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['d88612bd8f9b349b'] = function (stdClass $record) : mixed {
        return $this->valueIndexOf(array (
  'index_of' => 
  array (
    0 => 
    array (
      'lookup' => 
      array (
        'over' => 'line',
        'key' => 
        array (
          'if' => 
          array (
            0 => 
            array (
              'matches' => 
              array (
                0 => 
                array (
                  'f' => 'item.text',
                ),
                1 => '\\S',
              ),
            ),
            1 => 
            array (
              'if' => 
              array (
                0 => 
                array (
                  'in' => 
                  array (
                    0 => 
                    array (
                      'f' => 'item.leaf',
                    ),
                    1 => 
                    array (
                      0 => 'caption',
                      1 => 'definition_term',
                      2 => 'heading',
                      3 => 'line',
                      4 => 'paragraph',
                      5 => 'table_cell',
                      6 => 'table_row',
                    ),
                  ),
                ),
                1 => 
                array (
                  'f' => 'item.quote_depth',
                ),
                2 => 0,
              ),
            ),
            2 => false,
          ),
        ),
        'value' => 
        array (
          'v' => 'depth',
        ),
        'before' => true,
        'field' => 'ancestors',
      ),
    ),
    1 => 'definition_list',
  ),
), $record);
    };
    $functions['c56f4a26a7a78b2f'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'matches' => 
        array (
          0 => 
          array (
            'f' => 'item.text',
          ),
          1 => '\\S',
        ),
      ),
      1 => 
      array (
        'if' => 
        array (
          0 => 
          array (
            'in' => 
            array (
              0 => 
              array (
                'f' => 'item.leaf',
              ),
              1 => 
              array (
                0 => 'caption',
                1 => 'definition_term',
                2 => 'heading',
                3 => 'line',
                4 => 'paragraph',
                5 => 'table_cell',
                6 => 'table_row',
              ),
            ),
          ),
          1 => 
          array (
            'f' => 'item.quote_depth',
          ),
          2 => 0,
        ),
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'v' => 'depth',
  ),
  'before' => true,
  'field' => 'ancestor_ids',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->variable('depth', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['65e1897f12726800'] = function (stdClass $record) : mixed {
        return $this->variable('host_index', $record);
    };
    $functions['63b058274f9ee5f1'] = function (stdClass $record) : mixed {
        return $this->moreNth(array (
  0 => 
  array (
    'lookup' => 
    array (
      'over' => 'line',
      'key' => 
      array (
        'if' => 
        array (
          0 => 
          array (
            'matches' => 
            array (
              0 => 
              array (
                'f' => 'item.text',
              ),
              1 => '\\S',
            ),
          ),
          1 => 
          array (
            'if' => 
            array (
              0 => 
              array (
                'in' => 
                array (
                  0 => 
                  array (
                    'f' => 'item.leaf',
                  ),
                  1 => 
                  array (
                    0 => 'caption',
                    1 => 'definition_term',
                    2 => 'heading',
                    3 => 'line',
                    4 => 'paragraph',
                    5 => 'table_cell',
                    6 => 'table_row',
                  ),
                ),
              ),
              1 => 
              array (
                'f' => 'item.quote_depth',
              ),
              2 => 0,
            ),
          ),
          2 => false,
        ),
      ),
      'value' => 
      array (
        'v' => 'depth',
      ),
      'before' => true,
      'field' => 'ancestor_ids',
    ),
  ),
  1 => 
  array (
    'v' => 'host_index',
  ),
), $record, 'nth');
    };
    $functions['eff907523e63dcd3'] = function (stdClass $record) : mixed {
        return self::truthy(self::compareValue('ge', $this->variable('host_index', $record), 0)) ? $this->generatedRuleCache['line markdown-definition-paragraph']['63b058274f9ee5f1']($record) : '';
    };
    $functions['4b334045c3d9bcaa'] = function (stdClass $record) : mixed {
        return $this->simpleRelatedField($record, 'item', 'identity');
    };
    $functions['dd4c9c94ecf3ecd8'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'definition_list',
  ),
  'key' => 
  array (
    'f' => 'item.identity',
  ),
  'value' => 
  array (
    'v' => 'host_list',
  ),
  'field' => 'column',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->variable('host_list', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['0215a45e8cca7caa'] = function (stdClass $record) : mixed {
        return $this->variable('content_start', $record);
    };
    $functions['3239c09d5b98f5d7'] = function (stdClass $record) : mixed {
        return $this->variable('depth', $record);
    };
    $functions['92bd618ee1b84675'] = function (stdClass $record) : mixed {
        return $this->moreColumn(array (
  0 => 
  array (
    'v' => 'content_start',
  ),
  1 => 
  array (
    'v' => 'depth',
  ),
), $record, 'column');
    };

    return $functions;
};