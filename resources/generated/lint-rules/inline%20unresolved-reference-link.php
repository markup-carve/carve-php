<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['ef60ec16f8dccb5c'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy($this->field('node.key', $record) !== null) === false) {
            return false;
        }
        if (self::truthy((self::truthy((self::truthy((($record->type ?? null) === ('link'))) && self::truthy((!self::truthy($this->field('node.href', $record) !== null))))) || self::truthy((self::truthy((($record->type ?? null) === ('image'))) && self::truthy((!self::truthy($this->field('node.src', $record) !== null))))))) === false) {
            return false;
        }
        return true;
    };
    $functions['8173b4dc39e75d94'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('item.node.key', $record);
    };
    $functions['1f3774df07c699af'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreFold(array (
  'f' => 'item.node.key',
), $record, 'fold');
    };
    $functions['2956ac81d36a217f'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('node.key', $record);
    };
    $functions['49f2bac5851652e9'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreFold(array (
  'f' => 'node.key',
), $record, 'fold');
    };
    $functions['b4eb5dd0d4227226'] = function (stdClass $record) use (&$functions): mixed {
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
    'fold' => 
    array (
      'f' => 'item.node.key',
    ),
  ),
  'value' => 
  array (
    'fold' => 
    array (
      'f' => 'node.key',
    ),
  ),
  'all' => true,
  'field' => 'node.key',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $functions['49f2bac5851652e9']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['4d61898372c79ec1'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'item', 'heading_text');
    };
    $functions['238390a1ca26bc39'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreFoldSpace(array (
  'f' => 'item.heading_text',
), $record, 'fold_space');
    };
    $functions['64073960e25f9c93'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreFold(array (
  'fold_space' => 
  array (
    'f' => 'item.heading_text',
  ),
), $record, 'fold');
    };
    $functions['d7bfa4aa6a0c6b1e'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy($this->field('item.heading_text', $record) !== null) ? $functions['64073960e25f9c93']($record) : false;
    };
    $functions['64407d23cfe6705a'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('item.heading_text', $record) !== null;
    };
    $functions['0d5e1a77cb8ad076'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('key_text', $record);
    };
    $functions['9de619aad665e710'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreFoldSpace(array (
  'f' => 'key_text',
), $record, 'fold_space');
    };
    $functions['bb60d32e13847f8d'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreFold(array (
  'fold_space' => 
  array (
    'f' => 'key_text',
  ),
), $record, 'fold');
    };
    $functions['b2d84eb1b21c3440'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'id',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'has' => 'item.heading_text',
      ),
      1 => 
      array (
        'fold' => 
        array (
          'fold_space' => 
          array (
            'f' => 'item.heading_text',
          ),
        ),
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'fold' => 
    array (
      'fold_space' => 
      array (
        'f' => 'key_text',
      ),
    ),
  ),
  'all' => true,
  'field' => 'heading_text',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $functions['bb60d32e13847f8d']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['17f8259608828932'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('labels', $record);
    };
    $functions['7de76e60fd2ab034'] = function (stdClass $record) use (&$functions): mixed {
        return !self::truthy((($record->item ?? null) === ($this->field('node.key', $record))));
    };
    $functions['a722623b7ae4babd'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreFind(array (
  'in' => 
  array (
    'v' => 'labels',
  ),
  'where' => 
  array (
    'not' => 
    array (
      'eq' => 
      array (
        0 => 
        array (
          'f' => 'item',
        ),
        1 => 
        array (
          'f' => 'node.key',
        ),
      ),
    ),
  ),
), $record, 'find');
    };
    $functions['1af662d2a94e7ef3'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('ids', $record);
    };
    $functions['64efb8e0db0b49bd'] = function (stdClass $record) use (&$functions): mixed {
        return !self::truthy((($record->item ?? null) === ($this->field('key_text', $record))));
    };
    $functions['d767fb542141ee61'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreFind(array (
  'in' => 
  array (
    'v' => 'ids',
  ),
  'where' => 
  array (
    'not' => 
    array (
      'eq' => 
      array (
        0 => 
        array (
          'f' => 'item',
        ),
        1 => 
        array (
          'f' => 'key_text',
        ),
      ),
    ),
  ),
), $record, 'find');
    };
    $functions['e4291a983da680d7'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy(self::compareValue('ge', self::lengthValue($this->variable('label', $record)), 1)) ? $this->variable('label', $record) : (self::truthy((self::truthy((($record->type ?? null) === ('link'))) && self::truthy(self::compareValue('ge', self::lengthValue($this->variable('id', $record)), 1)))) ? $this->variable('id', $record) : '');
    };
    $functions['550ecf293f17a68b'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy(self::compareValue('ge', self::lengthValue($this->variable('labels', $record)), 1)) ? $this->variable('labels', $record) : $this->variable('ids', $record);
    };

    return $functions;
};