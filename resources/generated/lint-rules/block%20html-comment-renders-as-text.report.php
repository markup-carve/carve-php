<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['f47f84805dad6fe6'] = function (stdClass $record) : mixed {
        return $this->field('text', $record);
    };
    $functions['34f0142c38ae66a5'] = function (stdClass $record) : mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['o'][1] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), null) : "";
    };
    $functions['54f534845c5989e8'] = function (stdClass $record) : mixed {
        return $this->valueIndexOf(array (
  'index_of' => 
  array (
    0 => 
    array (
      'slice' => 
      array (
        0 => 
        array (
          'f' => 'text',
        ),
        1 => 
        array (
          'sub' => 
          array (
            0 => 
            array (
              'match' => 'o',
              'at' => 'end',
            ),
            1 => 
            array (
              'f' => 'start',
            ),
          ),
        ),
      ),
    ),
    1 => '-->',
  ),
), $record);
    };
    $functions['3de443dc5cc39dfe'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), 0, (self::integer($this->groups['o'][0] ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('(?:^|[^\\\\])\\\\(?:\\\\\\\\)*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'slice' => 
  array (
    0 => 
    array (
      'f' => 'text',
    ),
    1 => 0,
    2 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'o',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['42ad6a5e889bb934'] = function (stdClass $record) : mixed {
        if (self::truthy(self::compareValue('ge', $this->generatedRuleCache['block html-comment-renders-as-text']['54f534845c5989e8']($record), 0)) === false) {
            return false;
        }
        if (self::truthy(self::containsValue(self::sliceValue(self::sliceValue($this->field('text', $record), (self::integer($this->groups['o'][1] ?? null) - self::integer($record->start ?? null)), null, false), 0, $this->generatedRuleCache['block html-comment-renders-as-text']['54f534845c5989e8']($record), true), '
')) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['block html-comment-renders-as-text']['3de443dc5cc39dfe']($record)))) === false) {
            return false;
        }
        return true;
    };
    $functions['0951daab03d4b28b'] = function (stdClass $record) : mixed {
        return $this->groups['o'][0] ?? null;
    };
    $functions['de9bad3a681736e9'] = function (stdClass $record) : mixed {
        $a = $this->groups['o'][1] ?? null;
        $b = $this->generatedRuleCache['block html-comment-renders-as-text']['54f534845c5989e8']($record);
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->groups['o'][1] ?? null);
        $sum += self::integer($this->generatedRuleCache['block html-comment-renders-as-text']['54f534845c5989e8']($record));
        $sum += self::integer(3);
        return $sum;
    };

    return $functions;
};