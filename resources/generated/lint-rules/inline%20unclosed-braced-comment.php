<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['437d069fa0b7b361'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('(?:^|[^\\\\])(?:\\\\\\\\)*(?<o>\\{%)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) : mixed {
        return $record->end ?? null;
    };
    $functions['5dc36b154a081023'] = function (stdClass $record) : mixed {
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
  'field' => 'leaf_next.blank',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['d55eafd1a131e595'] = function (stdClass $record) : mixed {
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
  'field' => 'leaf_next.shape',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['a437f8c7e0073e66'] = function (stdClass $record) : mixed {
        $a = $this->simpleRelatedField($record, 'item', 'raw_body');
        $b = '%}';
        return is_array($a) ? in_array($b, $a, true) : (is_string($a) && str_contains($a, $b));
    };
    $functions['965ce833c7de100b'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'line',
  'key' => 
  array (
    'contains' => 
    array (
      0 => 
      array (
        'f' => 'item.raw_body',
      ),
      1 => '%}',
    ),
  ),
  'value' => true,
  'after' => true,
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
    $functions['58d23a540643fef2'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['inline unclosed-braced-comment']['437d069fa0b7b361']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::containsValue(self::sliceValue($this->field('text', $record), (self::integer($this->groups['o'][1] ?? null) - self::integer($record->start ?? null)), null, false), '%}')))) === false) {
            return false;
        }
        if (self::truthy((($this->generatedRuleCache['inline unclosed-braced-comment']['5dc36b154a081023']($record)) === (false))) === false) {
            return false;
        }
        if (self::truthy((($this->generatedRuleCache['inline unclosed-braced-comment']['d55eafd1a131e595']($record)) !== ('region_marker'))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('ge', $this->generatedRuleCache['inline unclosed-braced-comment']['965ce833c7de100b']($record), 0)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};