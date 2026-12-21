<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['13af0cbd5130fa68'] = function (stdClass $record) : mixed {
        return $record->end ?? null;
    };
    $functions['f42d89785647b8fa'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'before' => true,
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
    $functions['c817749ee8bf1104'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'f' => 'end',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['bcbe31fe9085f100'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'f' => 'end',
  ),
  'field' => 'leaf_start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['950ad06634d8f0ae'] = function (stdClass $record) : mixed {
        $a = $record->start ?? null;
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($record->start ?? null);
        $sum += self::integer(1);
        return $sum;
    };
    $functions['021921bddc5f8bce'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'add' => 
    array (
      0 => 
      array (
        'f' => 'start',
      ),
      1 => 1,
    ),
  ),
  'field' => 'body_start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['f47f84805dad6fe6'] = function (stdClass $record) : mixed {
        return $this->field('text', $record);
    };
    $functions['edf64d0e96becd02'] = function (stdClass $record) : mixed {
        return self::truthy(self::containsValue($this->field('item.text', $record), self::sliceValue($this->field('text', $record), (self::integer($this->groups['d'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['d'][1] ?? null) - self::integer($record->start ?? null)), true))) ? $this->simpleRelatedField($record, 'item', 'leaf_start') : false;
    };
    $functions['b40dcefad6d39c74'] = function (stdClass $record) : mixed {
        $a = $this->field('item.text', $record);
        $b = self::sliceValue($this->field('text', $record), (self::integer($this->groups['d'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['d'][1] ?? null) - self::integer($record->start ?? null)), true);
        return is_array($a) ? in_array($b, $a, true) : (is_string($a) && is_string($b) && str_contains($a, $b));
    };
    $functions['c146c8ca3245cd46'] = function (stdClass $record) : mixed {
        return $this->simpleRelatedField($record, 'item', 'leaf_start');
    };
    $functions['28ee0258d0331077'] = function (stdClass $record) : mixed {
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
        'contains' => 
        array (
          0 => 
          array (
            'f' => 'item.text',
          ),
          1 => 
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
                    'match' => 'd',
                  ),
                  1 => 
                  array (
                    'f' => 'start',
                  ),
                ),
              ),
              2 => 
              array (
                'sub' => 
                array (
                  0 => 
                  array (
                    'match' => 'd',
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
        ),
      ),
      1 => 
      array (
        'f' => 'item.leaf_start',
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'v' => 'leaf_start',
  ),
  'after' => true,
  'from' => 
  array (
    'f' => 'end',
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->variable('leaf_start', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['4d5402f4623d162f'] = function (stdClass $record) : mixed {
        $a = $this->groups['d'][0] ?? null;
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->groups['d'][0] ?? null);
        $sum += self::integer(1);
        return $sum;
    };
    $functions['2f756964f213296a'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'add' => 
    array (
      0 => 
      array (
        'match' => 'd',
      ),
      1 => 1,
    ),
  ),
  'field' => 'raw_body',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['361568917e7e8581'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'add' => 
    array (
      0 => 
      array (
        'match' => 'd',
      ),
      1 => 1,
    ),
  ),
  'field' => 'body_start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['649a5e6b315f482c'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = self::sliceValue($this->generatedRuleCache['inline unclosed-inline-emphasis']['2f756964f213296a']($record), 0, (self::integer($this->groups['d'][0] ?? null) - self::integer($this->generatedRuleCache['inline unclosed-inline-emphasis']['361568917e7e8581']($record))), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('\\]\\($', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'slice' => 
  array (
    0 => 
    array (
      'lookup' => 
      array (
        'over' => 'line',
        'key' => true,
        'value' => true,
        'before' => true,
        'from' => 
        array (
          'add' => 
          array (
            0 => 
            array (
              'match' => 'd',
            ),
            1 => 1,
          ),
        ),
        'field' => 'raw_body',
      ),
    ),
    1 => 0,
    2 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'd',
        ),
        1 => 
        array (
          'lookup' => 
          array (
            'over' => 'line',
            'key' => true,
            'value' => true,
            'before' => true,
            'from' => 
            array (
              'add' => 
              array (
                0 => 
                array (
                  'match' => 'd',
                ),
                1 => 1,
              ),
            ),
            'field' => 'body_start',
          ),
        ),
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['dfa9fc345c277491'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = self::sliceValue($this->variable('last_text', $record), (self::integer($this->groups['d'][0] ?? null) - self::integer($this->variable('last_start', $record))), null, false);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^/[A-Za-z0-9_]+[.!?,;:]*\\s*$', '', true);
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'slice' => 
  array (
    0 => 
    array (
      'v' => 'last_text',
    ),
    1 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'd',
        ),
        1 => 
        array (
          'v' => 'last_start',
        ),
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['9a344d0da9a9a345'] = function (stdClass $record) : mixed {
        return $this->variable('last_start', $record);
    };
    $functions['e5e3c1776b45e726'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => true,
  'value' => true,
  'after' => true,
  'from' => 
  array (
    'v' => 'last_start',
  ),
  'field' => 'leaf_start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['2842404cd26584b7'] = function (stdClass $record) : mixed {
        if (self::truthy((self::truthy(((self::sliceValue($this->field('text', $record), (self::integer($this->groups['b'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['b'][1] ?? null) - self::integer($record->start ?? null)), true)) !== (''))) || self::truthy((($this->variable('first_body', $record)) === ($record->start ?? null))))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::containsValue(self::sliceValue($this->field('text', $record), (self::integer($this->groups['d'][1] ?? null) - self::integer($record->start ?? null)), null, false), self::sliceValue($this->field('text', $record), (self::integer($this->groups['d'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['d'][1] ?? null) - self::integer($record->start ?? null)), true))))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::containsValue(self::sliceValue($this->variable('last_text', $record), (self::integer($record->end ?? null) - self::integer($this->variable('last_start', $record))), null, false), self::sliceValue($this->field('text', $record), (self::integer($this->groups['d'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['d'][1] ?? null) - self::integer($record->start ?? null)), true))))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::compareValue('ge', $this->generatedRuleCache['inline unclosed-inline-emphasis']['28ee0258d0331077']($record), 0)))) === false) {
            return false;
        }
        if (self::truthy((self::truthy(((self::sliceValue($this->field('text', $record), (self::integer($this->groups['d'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['d'][1] ?? null) - self::integer($record->start ?? null)), true)) === ('*'))) || self::truthy((!self::truthy((self::truthy($this->generatedRuleCache['inline unclosed-inline-emphasis']['649a5e6b315f482c']($record)) || self::truthy((self::truthy(self::compareValue('ge', $this->groups['d'][0] ?? null, $this->variable('last_start', $record))) && self::truthy($this->generatedRuleCache['inline unclosed-inline-emphasis']['dfa9fc345c277491']($record)) && self::truthy((!self::truthy((($this->generatedRuleCache['inline unclosed-inline-emphasis']['e5e3c1776b45e726']($record)) === ($this->variable('leaf_start', $record)))))))))))))) === false) {
            return false;
        }
        return true;
    };
    $functions['a5080abb6d680de0'] = function (stdClass $record) : mixed {
        return $this->groups['d'][0] ?? null;
    };
    $functions['5713a56ef7c78946'] = function (stdClass $record) : mixed {
        return $this->groups['d'][1] ?? null;
    };
    $functions['fc99c97aa29447ef'] = function (stdClass $record) : mixed {
        return self::truthy(((self::sliceValue($this->field('text', $record), (self::integer($this->groups['d'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['d'][1] ?? null) - self::integer($record->start ?? null)), true)) === ('*'))) ? 'strong' : 'emphasis';
    };

    return $functions;
};