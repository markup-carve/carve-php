<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['7af92e7e16fdd810'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($this->variable('owner', $record)) === ('frontmatter'))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->variable('target', $record)))) === false) {
            return false;
        }
        return true;
    };
    $functions['9480caf70d589835'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'item', 'id');
    };
    $functions['1906cb6a9a979bdf'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreNfc(array (
  'f' => 'item.id',
), $record, 'nfc');
    };
    $functions['2956ac81d36a217f'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('node.key', $record);
    };
    $functions['4447f6596c5937a6'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreNfc(array (
  'f' => 'node.key',
), $record, 'nfc');
    };
    $functions['96ab8afb0510e132'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'id',
  'key' => 
  array (
    'nfc' => 
    array (
      'f' => 'item.id',
    ),
  ),
  'value' => 
  array (
    'nfc' => 
    array (
      'f' => 'node.key',
    ),
  ),
  'field' => 'owner',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $functions['4447f6596c5937a6']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['687ecc987c2a3ee4'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy($this->simpleRelatedField($record, 'item', 'xref')) ? $functions['1906cb6a9a979bdf']($record) : false;
    };
    $functions['ec26eecd1e45bc4c'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'item', 'xref');
    };
    $functions['bae46fd51ea8f9d9'] = function (stdClass $record) use (&$functions): mixed {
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
        'f' => 'item.xref',
      ),
      1 => 
      array (
        'nfc' => 
        array (
          'f' => 'item.id',
        ),
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'nfc' => 
    array (
      'f' => 'node.key',
    ),
  ),
  'field' => 'xref',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $functions['4447f6596c5937a6']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };

    return $functions;
};