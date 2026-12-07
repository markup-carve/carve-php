<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['4a8ed13b00258545'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->variable('next_text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[ \\t]+[^ \\t]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'v' => 'next_text',
), $record));
        return true;
    };
    $functions['c41c440b43dfbc7f'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->variable('next_raw', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'v' => 'next_raw',
), $record));
        return true;
    };
    $functions['1e45be706be52863'] = function (stdClass $record) : mixed {
        return $this->variable('next_raw', $record);
    };
    $functions['44037de120cb680b'] = function (stdClass $record) : mixed {
        return $this->moreAttributeLine(array (
  'v' => 'next_raw',
), $record, 'attribute_line');
    };
    $functions['1bce15e5f340016d'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->variable('next_raw', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\') (?<attr>\\{.*)$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'v' => 'next_raw',
), $record));
        return true;
    };
    $functions['be7f221a3a8d80e6'] = function (stdClass $record) : mixed {
        $a = $this->variable('next_raw', $record);
        $b = $this->groups['attr'][0] ?? null;
        return is_string($a) ? self::slice($a, self::integer($b), self::integer(self::lengthValue($this->variable('next_raw', $record)))) : "";
    };
    $functions['88690bcb469781dc'] = function (stdClass $record) : mixed {
        return $this->moreAttributeLine(array (
  'slice' => 
  array (
    0 => 
    array (
      'v' => 'next_raw',
    ),
    1 => 
    array (
      'match' => 'attr',
    ),
    2 => 
    array (
      'len' => 
      array (
        'v' => 'next_raw',
      ),
    ),
  ),
), $record, 'attribute_line');
    };
    $functions['d2c12cdbe2b04802'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['block link-definition-indented-line']['4a8ed13b00258545']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy($this->generatedRuleCache['block link-definition-indented-line']['c41c440b43dfbc7f']($record)) || self::truthy($this->generatedRuleCache['block link-definition-indented-line']['44037de120cb680b']($record)) || self::truthy((self::truthy($this->generatedRuleCache['block link-definition-indented-line']['1bce15e5f340016d']($record)) && self::truthy($this->generatedRuleCache['block link-definition-indented-line']['88690bcb469781dc']($record)))))))) === false) {
            return false;
        }
        return true;
    };
    $functions['30936913979b79ed'] = function (stdClass $record) : mixed {
        return !self::truthy(self::startsValue($this->simpleRelatedField($record, 'item', 'raw_body'), '%%'));
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) : mixed {
        return $record->end ?? null;
    };
    $functions['e87908e70255ac53'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => 
  array (
    'not' => 
    array (
      'starts' => 
      array (
        0 => 
        array (
          'f' => 'item.raw_body',
        ),
        1 => '%%',
      ),
    ),
  ),
  'value' => true,
  'after' => true,
  'from' => 
  array (
    'f' => 'end',
  ),
  'field' => 'text',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['e48a253403feb007'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => 
  array (
    'not' => 
    array (
      'starts' => 
      array (
        0 => 
        array (
          'f' => 'item.raw_body',
        ),
        1 => '%%',
      ),
    ),
  ),
  'value' => true,
  'after' => true,
  'from' => 
  array (
    'f' => 'end',
  ),
  'field' => 'raw_body',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['d506e8ccc7841ffa'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => 
  array (
    'not' => 
    array (
      'starts' => 
      array (
        0 => 
        array (
          'f' => 'item.raw_body',
        ),
        1 => '%%',
      ),
    ),
  ),
  'value' => true,
  'after' => true,
  'from' => 
  array (
    'f' => 'end',
  ),
  'field' => 'body_start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['688ddc5eec2d2e0c'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => 
  array (
    'not' => 
    array (
      'starts' => 
      array (
        0 => 
        array (
          'f' => 'item.raw_body',
        ),
        1 => '%%',
      ),
    ),
  ),
  'value' => true,
  'after' => true,
  'from' => 
  array (
    'f' => 'end',
  ),
  'field' => 'body_end',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };

    return $functions;
};