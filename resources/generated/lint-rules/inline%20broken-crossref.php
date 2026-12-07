<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['d114dcd7ebc1d0df'] = function (stdClass $record) : mixed {
        if (self::truthy((!self::truthy((($this->variable('exact_owner', $record)) === ('frontmatter'))))) === false) {
            return false;
        }
        if (self::truthy((($this->field('node.namespace', $record)) === ('heading'))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->field('node.href', $record) !== null))) === false) {
            return false;
        }
        return true;
    };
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

    return $functions;
};