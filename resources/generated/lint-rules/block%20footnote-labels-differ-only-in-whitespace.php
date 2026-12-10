<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['171ca897b15b85e7'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\[\\^(?<label>[^\\]]*)\\]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['282e36ec82a24131'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['block footnote-labels-differ-only-in-whitespace']['171ca897b15b85e7']($record)) === false) {
            return false;
        }
        if (self::truthy((($this->variable('twin_start', $record)) !== ($record->start ?? null))) === false) {
            return false;
        }
        if (self::truthy((($this->variable('twin_label', $record)) !== ($this->variable('label', $record)))) === false) {
            return false;
        }
        return true;
    };
    $functions['3757798ecad183ca'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('item.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\[\\^[^\\]]*\\]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'item.text',
), $record));
        return true;
    };
    $functions['8689810b6a13f380'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['block footnote-labels-differ-only-in-whitespace']['3757798ecad183ca']($record)) ? $this->field('item.node.key', $record) : '';
    };
    $functions['8173b4dc39e75d94'] = function (stdClass $record) : mixed {
        return $this->field('item.node.key', $record);
    };
    $functions['cfd825278ccc97d6'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'footnote',
  ),
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'matches' => 
        array (
          0 => 
          array (
            'f' => 'item.text',
          ),
          1 => '^\\[\\^[^\\]]*\\]',
        ),
      ),
      1 => 
      array (
        'f' => 'item.node.key',
      ),
      2 => '',
    ),
  ),
  'value' => 
  array (
    'f' => 'node.key',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('node.key', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['3e5e105f642c4b56'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'footnote',
  ),
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'matches' => 
        array (
          0 => 
          array (
            'f' => 'item.text',
          ),
          1 => '^\\[\\^[^\\]]*\\]',
        ),
      ),
      1 => 
      array (
        'f' => 'item.node.key',
      ),
      2 => '',
    ),
  ),
  'value' => 
  array (
    'f' => 'node.key',
  ),
  'field' => 'text',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->field('node.key', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['fd95be13678dc502'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['block footnote-labels-differ-only-in-whitespace']['171ca897b15b85e7']($record)) ? self::sliceValue($this->field('text', $record), 2, (self::integer($this->groups['label'][1] ?? null) - self::integer($record->start ?? null)), true) : '';
    };
    $functions['e5b79b7b8f3cf9fa'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->variable('twin_text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\[\\^(?<label>[^\\]]*)\\]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'v' => 'twin_text',
), $record));
        return true;
    };
    $functions['708d4abf7d181086'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['block footnote-labels-differ-only-in-whitespace']['e5b79b7b8f3cf9fa']($record)) ? self::sliceValue($this->variable('twin_text', $record), 2, $this->groups['label'][1] ?? null, true) : '';
    };

    return $functions;
};