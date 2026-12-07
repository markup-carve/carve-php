<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['e56c63fa9e8d01f0'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->simpleRelatedField($record, 'prev', 'raw_body');
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:\\[[^^]|\\[$|\\*\\[)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'prev.raw_body',
), $record));
        return true;
    };
    $functions['4e99bd0d7e675bae'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('prev.text', $record), 0, (self::integer($this->simpleRelatedField($record, 'prev', 'body_start')) - self::integer($this->simpleRelatedField($record, 'prev', 'start'))), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\s*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'slice' => 
  array (
    0 => 
    array (
      'f' => 'prev.text',
    ),
    1 => 0,
    2 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'f' => 'prev.body_start',
        ),
        1 => 
        array (
          'f' => 'prev.start',
        ),
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['eef6c5427b369451'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\s*> ', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['7daae4c518c9e96d'] = function (stdClass $record) : mixed {
        if (self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'caption',
  1 => 'definition_term',
  2 => 'heading',
  3 => 'line',
  4 => 'paragraph',
)), true)) === false) {
            return false;
        }
        if (self::truthy(self::startsValue($record->body ?? null, '^ ')) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::containsValue($this->field('ancestors', $record), 'caption')))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy($this->field('prev', $record) !== null) && self::truthy((!self::truthy(in_array($this->simpleRelatedField($record, 'prev', 'leaf'), self::set(array (
  0 => 'caption',
  1 => 'definition_term',
  2 => 'heading',
  3 => 'line',
  4 => 'paragraph',
)), true)))) && self::truthy($this->generatedRuleCache['line unattached-caption']['e56c63fa9e8d01f0']($record)) && self::truthy($this->generatedRuleCache['line unattached-caption']['4e99bd0d7e675bae']($record)) && self::truthy((!self::truthy($this->generatedRuleCache['line unattached-caption']['eef6c5427b369451']($record)))))))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};