<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['4ecd56b4b4fe9629'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->leaf ?? null;
        $b = array (
  0 => 'caption',
  1 => 'definition_term',
  2 => 'heading',
  3 => 'line',
  4 => 'paragraph',
);
        return in_array($a, self::set($b), true);
    };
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

    return $functions;
};