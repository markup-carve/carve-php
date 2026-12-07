<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['7d62a78bf45efd1d'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('last_line.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?<pre>[ \\t>]*)(?<close>`{3,})[ \\t]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'last_line.text',
), $record));
        return true;
    };
    $functions['8f8e07674528b317'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->simpleRelatedField($record, 'last_line', 'body');
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^`{3,}$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'last_line.body',
), $record));
        return true;
    };
    $functions['c70fb7607ec35642'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('line.text', $record), 0, $this->variable('at', $record), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('[^ \\t>]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'slice' => 
  array (
    0 => 
    array (
      'f' => 'line.text',
    ),
    1 => 0,
    2 => 
    array (
      'v' => 'at',
    ),
  ),
), $record));
        return true;
    };
    $functions['29b3fd2f41e7205f'] = function (stdClass $record) : mixed {
        return $this->groups['close'][0] ?? null;
    };
    $functions['7f1db91ad8c30e83'] = function (stdClass $record) : mixed {
        return $this->simpleRelatedField($record, 'last_line', 'quote_depth');
    };
    $functions['9efcdaf17fa00a28'] = function (stdClass $record) : mixed {
        return $this->moreColumn(array (
  0 => 
  array (
    'match' => 'close',
  ),
  1 => 
  array (
    'f' => 'last_line.quote_depth',
  ),
), $record, 'column');
    };
    $functions['fc5bcc69b5a99b98'] = function (stdClass $record) : mixed {
        if (self::truthy(self::compareValue('gt', $this->simpleRelatedField($record, 'last_line', 'number'), $this->simpleRelatedField($record, 'line', 'number'))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('ge', self::lengthValue($this->variable('run', $record)), 3)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block fence-closer-indented']['7d62a78bf45efd1d']($record)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block fence-closer-indented']['8f8e07674528b317']($record)) === false) {
            return false;
        }
        if (self::truthy((((self::integer($this->groups['close'][0] ?? null) - self::integer($this->simpleRelatedField($record, 'last_line', 'start')))) !== ($this->variable('at', $record)))) === false) {
            return false;
        }
        if (self::truthy(self::startsValue(self::sliceValue($this->field('last_line.text', $record), (self::integer($this->groups['close'][0] ?? null) - self::integer($this->simpleRelatedField($record, 'last_line', 'start'))), null, false), $this->variable('run', $record))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy(in_array($this->simpleRelatedField($record, 'owner', 'type'), self::set(array (
  0 => 'list_item',
  1 => 'description',
  2 => 'footnote',
)), true)) && self::truthy($this->generatedRuleCache['block fence-closer-indented']['c70fb7607ec35642']($record)) && self::truthy(self::compareValue('le', $this->generatedRuleCache['block fence-closer-indented']['9efcdaf17fa00a28']($record), $this->simpleRelatedField($record, 'owner', 'content_column'))))))) === false) {
            return false;
        }
        return true;
    };
    $functions['e0966921a1b2f93c'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('line.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[^`]*(?<run>`{3,})', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'line.text',
), $record));
        return true;
    };
    $functions['e532054d9f7fd570'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['block fence-closer-indented']['e0966921a1b2f93c']($record)) ? self::sliceValue($this->field('line.text', $record), (self::integer($this->groups['run'][0] ?? null) - self::integer($this->simpleRelatedField($record, 'line', 'start'))), (self::integer($this->groups['run'][1] ?? null) - self::integer($this->simpleRelatedField($record, 'line', 'start'))), true) : '';
    };
    $functions['bd07d51d56e2f6fb'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['block fence-closer-indented']['e0966921a1b2f93c']($record)) ? (self::integer($this->groups['run'][0] ?? null) - self::integer($this->simpleRelatedField($record, 'line', 'start'))) : -1;
    };

    return $functions;
};