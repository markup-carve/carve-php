<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['0f2bd0710addbc96'] = function (stdClass $record) : mixed {
        if (self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'caption',
  1 => 'cell_paragraph',
  2 => 'definition_term',
  3 => 'heading',
  4 => 'line',
  5 => 'paragraph',
)), true)) === false) {
            return false;
        }
        if (self::truthy(self::containsValue($this->field('text', $record), '{')) === false) {
            return false;
        }
        return true;
    };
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
    $functions['e3c327583e4363c8'] = function (stdClass $record) : mixed {
        $a = $this->generatedRuleCache['inline unattached-inline-attribute']['f42d89785647b8fa']($record);
        $b = (self::integer($record->end ?? null) - self::integer($this->generatedRuleCache['inline unattached-inline-attribute']['c817749ee8bf1104']($record)));
        return is_string($a) ? self::slice($a, self::integer($b), null) : "";
    };
    $functions['d72eeeb769c6c1bb'] = function (stdClass $record) : mixed {
        return $this->valueIndexOf(array (
  'index_of' => 
  array (
    0 => 
    array (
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
              'f' => 'end',
            ),
            'field' => 'text',
          ),
        ),
        1 => 
        array (
          'sub' => 
          array (
            0 => 
            array (
              'f' => 'end',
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
                  'f' => 'end',
                ),
                'field' => 'start',
              ),
            ),
          ),
        ),
      ),
    ),
    1 => '|',
  ),
), $record);
    };
    $functions['28ebb11356899f85'] = function (stdClass $record) : mixed {
        return rtrim(self::string(self::sliceValue(self::sliceValue($this->generatedRuleCache['inline unattached-inline-attribute']['f42d89785647b8fa']($record), (self::integer($record->end ?? null) - self::integer($this->generatedRuleCache['inline unattached-inline-attribute']['c817749ee8bf1104']($record))), null, false), 0, $this->generatedRuleCache['inline unattached-inline-attribute']['d72eeeb769c6c1bb']($record), true)), " \t");
    };
    $functions['a89bf4bd4f3ac5bc'] = function (stdClass $record) : mixed {
        $a = $this->generatedRuleCache['inline unattached-inline-attribute']['d72eeeb769c6c1bb']($record);
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->generatedRuleCache['inline unattached-inline-attribute']['d72eeeb769c6c1bb']($record));
        $sum += self::integer(1);
        return $sum;
    };
    $functions['e8f5bcd0858e68d6'] = function (stdClass $record) : mixed {
        return rtrim(self::string(self::sliceValue(self::sliceValue($this->generatedRuleCache['inline unattached-inline-attribute']['f42d89785647b8fa']($record), (self::integer($record->end ?? null) - self::integer($this->generatedRuleCache['inline unattached-inline-attribute']['c817749ee8bf1104']($record))), null, false), $this->generatedRuleCache['inline unattached-inline-attribute']['a89bf4bd4f3ac5bc']($record), null, false)), " \t");
    };
    $functions['d85b0a7e059c8362'] = function (stdClass $record) : mixed {
        if (self::truthy(self::compareValue('ge', $this->generatedRuleCache['inline unattached-inline-attribute']['d72eeeb769c6c1bb']($record), 0)) === false) {
            return false;
        }
        if (self::truthy((($this->generatedRuleCache['inline unattached-inline-attribute']['28ebb11356899f85']($record)) === (''))) === false) {
            return false;
        }
        if (self::truthy((($this->generatedRuleCache['inline unattached-inline-attribute']['e8f5bcd0858e68d6']($record)) === (''))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};