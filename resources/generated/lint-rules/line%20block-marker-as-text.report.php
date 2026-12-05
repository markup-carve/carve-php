<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['bf2052473c82b997'] = function (stdClass $record) use (&$functions): mixed {
        $from = self::integer($record->leaf_start ?? null);
        $line = $record->line->text ?? $record->text ?? '';
        $start = $record->line->start ?? $record->start ?? 0;
        return rtrim(substr($line, $from - $start), " \t");
    };
    $functions['86b355144ac99590'] = function (stdClass $record) use (&$functions): mixed {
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
    $functions['53113b9bdd5b46f3'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy((self::truthy(self::compareValue('ge', $record->leaf_start ?? null, $record->start ?? null)) && self::truthy(self::compareValue('lt', $record->leaf_start ?? null, $record->end ?? null)))) ? $functions['bf2052473c82b997']($record) : (self::truthy($functions['86b355144ac99590']($record)) ? self::sliceValue($this->field('text', $record), (self::integer($this->groups['c'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['c'][1] ?? null) - self::integer($record->start ?? null)), true) : '');
    };
    $functions['a732deadab59079c'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy((self::truthy(self::compareValue('ge', $record->leaf_start ?? null, $record->start ?? null)) && self::truthy(self::compareValue('lt', $record->leaf_start ?? null, $record->end ?? null)))) ? $record->leaf_start ?? null : (self::truthy($functions['86b355144ac99590']($record)) ? $this->groups['c'][0] ?? null : $record->start ?? null);
    };
    $functions['67a15d81794ca41a'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy((!self::truthy((($this->simpleRelatedField($record, 'item', 'type')) === ('text'))))) ? $this->simpleRelatedField($record, 'item', 'start') : false;
    };
    $functions['0f3aa91069b3d922'] = function (stdClass $record) use (&$functions): mixed {
        return !self::truthy((($this->simpleRelatedField($record, 'item', 'type')) === ('text')));
    };
    $functions['e23a4bbbd310e92c'] = function (stdClass $record) use (&$functions): mixed {
        return $this->simpleRelatedField($record, 'item', 'start');
    };
    $functions['529a4a20f3769174'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'inline',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'not' => 
        array (
          'eq' => 
          array (
            0 => 
            array (
              'f' => 'item.type',
            ),
            1 => 'text',
          ),
        ),
      ),
      1 => 
      array (
        'f' => 'item.start',
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'v' => 'candidate_start',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->variable('candidate_start', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['a9a95225fdd22610'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy($record->leaf_first ?? null) === false) {
            return false;
        }
        if (self::truthy(self::startsValue($this->variable('candidate', $record), '~~~')) === false) {
            return false;
        }
        return true;
    };
    $functions['ba0d221210915383'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('candidate_start', $record);
    };
    $functions['cffc02bc3be54a7d'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->variable('candidate_start', $record);
        $b = self::lengthValue($this->variable('candidate', $record));
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->variable('candidate_start', $record));
        $sum += self::integer(self::lengthValue($this->variable('candidate', $record)));
        return $sum;
    };
    $functions['3413073ae2bb7a9e'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $this->variable('candidate', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^:{3,}\\S', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'v' => 'candidate',
), $record));
        return true;
    };
    $functions['e78db4e39042c92c'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy($record->leaf_first ?? null) === false) {
            return false;
        }
        if (self::truthy($functions['3413073ae2bb7a9e']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['9a3dd03f3c1c9010'] = function (stdClass $record) use (&$functions): mixed {
        static $pattern = null;
        $a = $this->variable('candidate', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\{[.#_A-Za-z]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'v' => 'candidate',
), $record));
        return true;
    };
    $functions['398ce436b50a1ec5'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('candidate', $record);
    };
    $functions['dcc38455a347f13c'] = function (stdClass $record) use (&$functions): mixed {
        return $this->moreAttributeLine(array (
  'v' => 'candidate',
), $record, 'attribute_line');
    };
    $functions['95f1d0e4048a55c0'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy($functions['9a3dd03f3c1c9010']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($functions['dcc38455a347f13c']($record)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::compareValue('ge', $this->variable('span', $record), 0)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};