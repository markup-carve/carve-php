<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['9480caf70d589835'] = function (stdClass $record) : mixed {
        return $this->simpleRelatedField($record, 'item', 'id');
    };
    $functions['1906cb6a9a979bdf'] = function (stdClass $record) : mixed {
        return $this->moreNfc(array (
  'f' => 'item.id',
), $record, 'nfc');
    };
    $functions['2956ac81d36a217f'] = function (stdClass $record) : mixed {
        return $this->field('node.key', $record);
    };
    $functions['4447f6596c5937a6'] = function (stdClass $record) : mixed {
        return $this->moreNfc(array (
  'f' => 'node.key',
), $record, 'nfc');
    };
    $functions['50a9222493dda98e'] = function (stdClass $record) : mixed {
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
  'field' => 'index',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->generatedRuleCache['inline broken-crossref']['4447f6596c5937a6']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['96ab8afb0510e132'] = function (stdClass $record) : mixed {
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
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->generatedRuleCache['inline broken-crossref']['4447f6596c5937a6']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['cc62ee477675cca2'] = function (stdClass $record) : mixed {
        return $this->moreFold(array (
  'f' => 'item.id',
), $record, 'fold');
    };
    $functions['a6923715f9edce8e'] = function (stdClass $record) : mixed {
        return self::truthy($this->simpleRelatedField($record, 'item', 'xref')) ? $this->generatedRuleCache['inline broken-crossref']['cc62ee477675cca2']($record) : false;
    };
    $functions['ec26eecd1e45bc4c'] = function (stdClass $record) : mixed {
        return $this->simpleRelatedField($record, 'item', 'xref');
    };
    $functions['49f2bac5851652e9'] = function (stdClass $record) : mixed {
        return $this->moreFold(array (
  'f' => 'node.key',
), $record, 'fold');
    };
    $functions['c52f4f5549404391'] = function (stdClass $record) : mixed {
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
        'fold' => 
        array (
          'f' => 'item.id',
        ),
      ),
      2 => false,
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
  'field' => 'id',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->generatedRuleCache['inline broken-crossref']['49f2bac5851652e9']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['687ecc987c2a3ee4'] = function (stdClass $record) : mixed {
        return self::truthy($this->simpleRelatedField($record, 'item', 'xref')) ? $this->generatedRuleCache['inline broken-crossref']['1906cb6a9a979bdf']($record) : false;
    };
    $functions['bae46fd51ea8f9d9'] = function (stdClass $record) : mixed {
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
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->generatedRuleCache['inline broken-crossref']['4447f6596c5937a6']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['8513c6e8aba6a588'] = function (stdClass $record) : mixed {
        if (self::truthy(self::compareValue('ge', $this->variable('exact_index', $record), 0)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->variable('exact_xref', $record)))) === false) {
            return false;
        }
        return true;
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) : mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) : mixed {
        return $record->end ?? null;
    };
    $functions['52d9ee9d73f1970d'] = function (stdClass $record) : mixed {
        return $this->variable('exact_owner', $record);
    };
    $functions['dd92e2b07dcc1499'] = function (stdClass $record) : mixed {
        $a = self::lengthValue($this->variable('case_ids', $record));
        $b = 1;
        return $a !== null && $a >= $b;
    };
    $functions['ac0bcdade2d90eb9'] = function (stdClass $record) : mixed {
        return $this->variable('case_ids', $record);
    };
    $functions['1ebb8ee9e1d4be5e'] = function (stdClass $record) : mixed {
        return $this->moreList(array (
  'v' => 'case_ids',
), $record, 'plain_list');
    };
    $functions['0b417a7ee33b7834'] = function (stdClass $record) : mixed {
        return self::string('the id ') . self::string($this->generatedRuleCache['inline broken-crossref']['1ebb8ee9e1d4be5e']($record)) . self::string(' differs only in case');
    };
    $functions['da8df31c00c0f5fb'] = function (stdClass $record) : mixed {
        return self::string('the ids ') . self::string($this->generatedRuleCache['inline broken-crossref']['1ebb8ee9e1d4be5e']($record)) . self::string(' differ only in case');
    };
    $functions['a6c7b289147d0218'] = function (stdClass $record) : mixed {
        return self::truthy(((self::lengthValue($this->variable('case_ids', $record))) === (1))) ? $this->generatedRuleCache['inline broken-crossref']['0b417a7ee33b7834']($record) : $this->generatedRuleCache['inline broken-crossref']['da8df31c00c0f5fb']($record);
    };

    return $functions;
};