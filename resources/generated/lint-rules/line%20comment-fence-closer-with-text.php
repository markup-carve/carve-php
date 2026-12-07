<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['95e3339247b2374d'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^%+(?:[ \\t]*[^ \\t%]|[ \\t]+%)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['763b4b08cb725db4'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->leaf ?? null) === ('comment_block'))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($record->leaf_first ?? null))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('ge', self::lengthValue($this->variable('opener', $record)), 3)) === false) {
            return false;
        }
        if (self::truthy(self::startsValue($record->body ?? null, $this->variable('opener', $record))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line comment-fence-closer-with-text']['95e3339247b2374d']($record)) === false) {
            return false;
        }
        return true;
    };
    $functions['e035c07c9cee7090'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('leaf_head.text', $record), (self::integer($record->leaf_start ?? null) - self::integer($this->field('leaf_head.start', $record))), null, false);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?<op>%+)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'slice' => 
  array (
    0 => 
    array (
      'f' => 'leaf_head.text',
    ),
    1 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'f' => 'leaf_start',
        ),
        1 => 
        array (
          'f' => 'leaf_head.start',
        ),
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['4bf698470924ed35'] = function (stdClass $record) : mixed {
        return self::truthy((self::truthy((($record->leaf ?? null) === ('comment_block'))) && self::truthy((!self::truthy($record->leaf_first ?? null))))) ? (self::truthy($this->generatedRuleCache['line comment-fence-closer-with-text']['e035c07c9cee7090']($record)) ? self::sliceValue(self::sliceValue($this->field('leaf_head.text', $record), (self::integer($record->leaf_start ?? null) - self::integer($this->field('leaf_head.start', $record))), null, false), 0, $this->groups['op'][1] ?? null, true) : '') : '';
    };

    return $functions;
};