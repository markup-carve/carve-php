<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['e67b55a80f0a4c77'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?<mark>#{1,6}|={1,6}) ', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['11032d1238acaf73'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['mark'][0] ?? null;
    };
    $functions['0ee54e43e5575f7e'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['mark'][1] ?? null;
    };
    $functions['81e5602387e73247'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $record->raw_body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^>(?: |$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'raw_body',
), $record));
        return true;
    };
    $functions['778b7a5639b59445'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?<mark>>)(?:[ \\x00]|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['08b584e14525fa05'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((self::truthy($functions['81e5602387e73247']($record)) && self::truthy($functions['778b7a5639b59445']($record)))) === false) {
            return false;
        }
        return true;
    };
    $functions['e2561c52dfded1a4'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?<mark>::) ', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['130dbc4a78e9577b'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?<mark>:) ', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['8d7505db458917d5'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy((self::truthy((($this->simpleRelatedField($record, 'item', 'shape')) !== ('attribute_line'))) && self::truthy((!self::truthy(self::startsValue($this->simpleRelatedField($record, 'item', 'raw_body'), '%%')))))) ? $this->simpleRelatedField($record, 'item', 'leaf_id') : false;
    };
    $functions['c742ce9d7b415527'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($this->simpleRelatedField($record, 'item', 'shape')) !== ('attribute_line'))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::startsValue($this->simpleRelatedField($record, 'item', 'raw_body'), '%%')))) === false) {
            return false;
        }
        return true;
    };
    $functions['f2fac1b3b0e6c919'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'item', 'leaf_id');
    };
    $functions['397d871ec00c658f'] = function (stdClass $record) use (&$functions): mixed {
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
        'all' => 
        array (
          0 => 
          array (
            'ne' => 
            array (
              0 => 
              array (
                'f' => 'item.shape',
              ),
              1 => 'attribute_line',
            ),
          ),
          1 => 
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
        ),
      ),
      1 => 
      array (
        'f' => 'item.leaf_id',
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'f' => 'leaf_id',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $itemRecord->leaf_id ?? null;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['b9d70cbd0f6f02e4'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->shape ?? null) === ('attribute_line'))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::compareValue('lt', $record->start ?? null, $functions['397d871ec00c658f']($record))))) === false) {
            return false;
        }
        return true;
    };
    $functions['102d5790f14b8546'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_start ?? null;
    };
    $functions['1bb43a8acc2c8790'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_end ?? null;
    };
    $functions['ba7c11b9317337ba'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?<mark>\\*?\\[.*?\\]:)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['67880afb43a8f462'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy($functions['ba7c11b9317337ba']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::containsValue($this->field('ancestors', $record), 'footnote')))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};