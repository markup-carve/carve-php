<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['d4b66658f1f50d7b'] = function (stdClass $record) : mixed {
        return !self::truthy($this->simpleRelatedField($record, 'item', 'blank'));
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) : mixed {
        return $record->start ?? null;
    };
    $functions['7339d04567337695'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => 
  array (
    'not' => 
    array (
      'f' => 'item.blank',
    ),
  ),
  'value' => true,
  'after' => true,
  'from' => 
  array (
    'f' => 'start',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['016784286d7b1731'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('item.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('(?:^|\\n)[ \\t]*(?:carve|carve-version):[ \\t]*(?<v>\\S+)[ \\t]*(?:\\n|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'item.text',
), $record));
        return true;
    };
    $functions['90d6b54813e52c1a'] = function (stdClass $record) : mixed {
        if (self::truthy((($this->field('item.line.number', $record)) === (1))) === false) {
            return false;
        }
        if (self::truthy((($this->field('item.parent.type', $record)) === ('document'))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line carve-version-unsupported']['016784286d7b1731']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['0e3c9614bdb1cd1a'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'frontmatter',
  ),
  'key' => 
  array (
    'all' => 
    array (
      0 => 
      array (
        'eq' => 
        array (
          0 => 
          array (
            'f' => 'item.line.number',
          ),
          1 => 1,
        ),
      ),
      1 => 
      array (
        'eq' => 
        array (
          0 => 
          array (
            'f' => 'item.parent.type',
          ),
          1 => 'document',
        ),
      ),
      2 => 
      array (
        'matches' => 
        array (
          0 => 
          array (
            'f' => 'item.text',
          ),
          1 => '(?:^|\\n)[ \\t]*(?:carve|carve-version):[ \\t]*(?<v>\\S+)[ \\t]*(?:\\n|$)',
        ),
      ),
    ),
  ),
  'value' => true,
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['5276193dd5f5ff34'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->raw_body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^%%.*?carve-version:[ \\t]*(?<v>[^\\s;]*[^\\d.\\s;][^\\s;]*|\\.[^\\s;]*|[^\\s;]*\\.|[^\\s;]*\\.\\.[^\\s;]*|0*[1-9]\\d*(?:\\.\\d+)*|0+\\.0*(?:[3-9]|[1-9]\\d+)(?:\\.\\d+)*|0+\\.0*2(?:\\.0+)*\\.0*[1-9]\\d*(?:\\.\\d+)*)(?:[ \\t;]|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'raw_body',
), $record));
        return true;
    };
    $functions['1888d9cdb24a1877'] = function (stdClass $record) : mixed {
        if (self::truthy(self::startsValue($record->raw_body ?? null, '%%')) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::compareValue('ge', $this->generatedRuleCache['line carve-version-unsupported']['7339d04567337695']($record), 0)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::compareValue('ge', $this->generatedRuleCache['line carve-version-unsupported']['0e3c9614bdb1cd1a']($record), 0)))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line carve-version-unsupported']['5276193dd5f5ff34']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['f760188318dd0470'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->raw_body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^%%.*?carve-version:[ \\t]*(?<v>0*[1-9]\\d*(?:\\.\\d+)*|0+\\.0*(?:[3-9]|[1-9]\\d+)(?:\\.\\d+)*|0+\\.0*2(?:\\.0+)*\\.0*[1-9]\\d*(?:\\.\\d+)*)(?:[ \\t;]|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'raw_body',
), $record));
        return true;
    };
    $functions['f3679b86cfb1c2fb'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['line carve-version-unsupported']['f760188318dd0470']($record)) ? $this->groups['v'][0] ?? null : -1;
    };

    return $functions;
};