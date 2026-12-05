<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['3757798ecad183ca'] = function (stdClass $record) use (&$functions): mixed {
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
    $functions['8689810b6a13f380'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy($functions['3757798ecad183ca']($record)) ? $this->field('item.node.key', $record) : '';
    };
    $functions['8173b4dc39e75d94'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('item.node.key', $record);
    };
    $functions['cfd825278ccc97d6'] = function (stdClass $record) use (&$functions): mixed {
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
    $functions['3e5e105f642c4b56'] = function (stdClass $record) use (&$functions): mixed {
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
    $functions['171ca897b15b85e7'] = function (stdClass $record) use (&$functions): mixed {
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
    $functions['fd95be13678dc502'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy($functions['171ca897b15b85e7']($record)) ? self::sliceValue($this->field('text', $record), 2, (self::integer($this->groups['label'][1] ?? null) - self::integer($record->start ?? null)), true) : '';
    };
    $functions['e5b79b7b8f3cf9fa'] = function (stdClass $record) use (&$functions): mixed {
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
    $functions['708d4abf7d181086'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy($functions['e5b79b7b8f3cf9fa']($record)) ? self::sliceValue($this->variable('twin_text', $record), 2, $this->groups['label'][1] ?? null, true) : '';
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };
    $functions['74c68013f71c6205'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('label', $record);
    };
    $functions['f038ed8d366c20eb'] = function (stdClass $record) use (&$functions): mixed {
        return $this->variable('twin_label', $record);
    };
    $functions['24ca08c272e32551'] = function (stdClass $record) use (&$functions): mixed {
        $encoded = json_encode(Utf8::repair(self::string($this->field('node.key', $record))), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return substr($encoded, 1, -1);
    };

    return $functions;
};