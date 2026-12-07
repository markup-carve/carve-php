<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['709546b5af1f383d'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('item.opener_text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\s*[#=]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'item.opener_text',
), $record));
        return true;
    };
    $functions['cc3528058cfbf017'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'heading',
  ),
  'key' => 
  array (
    'matches' => 
    array (
      0 => 
      array (
        'f' => 'item.opener_text',
      ),
      1 => '^\\s*[#=]',
    ),
  ),
  'value' => true,
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['44e67d644f188748'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('item.opener_text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\s*#', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'item.opener_text',
), $record));
        return true;
    };
    $functions['4d83ea2d42aa163b'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'heading',
  ),
  'key' => 
  array (
    'matches' => 
    array (
      0 => 
      array (
        'f' => 'item.opener_text',
      ),
      1 => '^\\s*#',
    ),
  ),
  'value' => true,
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['a69c18ac5b6b3cd2'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('item.opener_text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\s*=', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'item.opener_text',
), $record));
        return true;
    };
    $functions['7a1ca3721338afaf'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'heading',
  ),
  'key' => 
  array (
    'matches' => 
    array (
      0 => 
      array (
        'f' => 'item.opener_text',
      ),
      1 => '^\\s*=',
    ),
  ),
  'value' => true,
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['1b5e6baf50dd1088'] = function (stdClass $record) : mixed {
        if (self::truthy((($this->generatedRuleCache['block heading-marker-mixed']['cc3528058cfbf017']($record)) === ($record->start ?? null))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('ge', $this->generatedRuleCache['block heading-marker-mixed']['4d83ea2d42aa163b']($record), 0)) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('ge', $this->generatedRuleCache['block heading-marker-mixed']['7a1ca3721338afaf']($record), 0)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};