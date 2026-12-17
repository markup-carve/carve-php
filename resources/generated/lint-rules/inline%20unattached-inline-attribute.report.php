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
    $functions['bfb97bbde2f11fc7'] = function (stdClass $record) : mixed {
        return $record->template_text ?? null;
    };
    $functions['72a957ab7c08f85d'] = function (stdClass $record) : mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['run'][0] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['run'][1] ?? null) - self::integer($record->start ?? null)))) : "";
    };
    $functions['d4ba04b772faf95c'] = function (stdClass $record) : mixed {
        return $this->moreAttributeLine(array (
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
          'match' => 'run',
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
          'match' => 'run',
          'at' => 'end',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
  ),
), $record, 'attribute_line');
    };
    $functions['6ea903d5d02e3ac5'] = function (stdClass $record) : mixed {
        $a = $this->groups['run'][0] ?? null;
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->groups['run'][0] ?? null);
        $sum += self::integer(1);
        return $sum;
    };
    $functions['53dc5b7ae23bc889'] = function (stdClass $record) : mixed {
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
        'match' => 'run',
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
    $functions['6d3fc2565af577dc'] = function (stdClass $record) : mixed {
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
        'match' => 'run',
      ),
      1 => 1,
    ),
  ),
  'field' => 'body_end',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['96180060854047eb'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['inline unattached-inline-attribute']['d4ba04b772faf95c']($record)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy((($this->groups['run'][0] ?? null) === ($this->generatedRuleCache['inline unattached-inline-attribute']['53dc5b7ae23bc889']($record)))) && self::truthy((self::truthy((($this->groups['run'][1] ?? null) === ($this->generatedRuleCache['inline unattached-inline-attribute']['6d3fc2565af577dc']($record)))) || self::truthy((self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'caption',
  1 => 'line',
  2 => 'paragraph',
)), true)) && self::truthy(in_array(self::sliceValue(self::sliceValue($this->field('text', $record), (self::integer($this->groups['run'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['run'][1] ?? null) - self::integer($record->start ?? null)), true), 1, 2, true), self::set(array (
  0 => '.',
  1 => '#',
  2 => '_',
  3 => 'A',
  4 => 'B',
  5 => 'C',
  6 => 'D',
  7 => 'E',
  8 => 'F',
  9 => 'G',
  10 => 'H',
  11 => 'I',
  12 => 'J',
  13 => 'K',
  14 => 'L',
  15 => 'M',
  16 => 'N',
  17 => 'O',
  18 => 'P',
  19 => 'Q',
  20 => 'R',
  21 => 'S',
  22 => 'T',
  23 => 'U',
  24 => 'V',
  25 => 'W',
  26 => 'X',
  27 => 'Y',
  28 => 'Z',
  29 => 'a',
  30 => 'b',
  31 => 'c',
  32 => 'd',
  33 => 'e',
  34 => 'f',
  35 => 'g',
  36 => 'h',
  37 => 'i',
  38 => 'j',
  39 => 'k',
  40 => 'l',
  41 => 'm',
  42 => 'n',
  43 => 'o',
  44 => 'p',
  45 => 'q',
  46 => 'r',
  47 => 's',
  48 => 't',
  49 => 'u',
  50 => 'v',
  51 => 'w',
  52 => 'x',
  53 => 'y',
  54 => 'z',
)), true)))))))))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy((($record->leaf ?? null) === ('cell_paragraph'))) && self::truthy((($this->groups['run'][0] ?? null) === ($record->start ?? null))) && self::truthy((($this->groups['run'][1] ?? null) === ($record->end ?? null))) && self::truthy($this->variable('last_cell', $record)))))) === false) {
            return false;
        }
        return true;
    };
    $functions['dd0ff99718657094'] = function (stdClass $record) : mixed {
        return $this->groups['run'][0] ?? null;
    };
    $functions['c402fbe5c4f436cb'] = function (stdClass $record) : mixed {
        return $this->groups['run'][1] ?? null;
    };
    $functions['45340cb9487a3891'] = function (stdClass $record) : mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['blk'][0] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['blk'][1] ?? null) - self::integer($record->start ?? null)))) : "";
    };
    $functions['eaeeb71c28c08540'] = function (stdClass $record) : mixed {
        return $this->moreAttributeLine(array (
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
          'match' => 'blk',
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
          'match' => 'blk',
          'at' => 'end',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
  ),
), $record, 'attribute_line');
    };
    $functions['64bcaeefb851edb1'] = function (stdClass $record) : mixed {
        if (self::truthy((!self::truthy($this->generatedRuleCache['inline unattached-inline-attribute']['d4ba04b772faf95c']($record)))) === false) {
            return false;
        }
        if (self::truthy((self::truthy($this->generatedRuleCache['inline unattached-inline-attribute']['eaeeb71c28c08540']($record)) && self::truthy((!self::truthy((self::truthy((($this->groups['run'][0] ?? null) === ($this->generatedRuleCache['inline unattached-inline-attribute']['53dc5b7ae23bc889']($record)))) && self::truthy((self::truthy((($this->groups['blk'][1] ?? null) === ($this->generatedRuleCache['inline unattached-inline-attribute']['6d3fc2565af577dc']($record)))) || self::truthy((self::truthy(in_array($record->leaf ?? null, self::set(array (
  0 => 'caption',
  1 => 'line',
  2 => 'paragraph',
)), true)) && self::truthy(in_array(self::sliceValue(self::sliceValue($this->field('text', $record), (self::integer($this->groups['run'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['run'][1] ?? null) - self::integer($record->start ?? null)), true), 1, 2, true), self::set(array (
  0 => '.',
  1 => '#',
  2 => '_',
  3 => 'A',
  4 => 'B',
  5 => 'C',
  6 => 'D',
  7 => 'E',
  8 => 'F',
  9 => 'G',
  10 => 'H',
  11 => 'I',
  12 => 'J',
  13 => 'K',
  14 => 'L',
  15 => 'M',
  16 => 'N',
  17 => 'O',
  18 => 'P',
  19 => 'Q',
  20 => 'R',
  21 => 'S',
  22 => 'T',
  23 => 'U',
  24 => 'V',
  25 => 'W',
  26 => 'X',
  27 => 'Y',
  28 => 'Z',
  29 => 'a',
  30 => 'b',
  31 => 'c',
  32 => 'd',
  33 => 'e',
  34 => 'f',
  35 => 'g',
  36 => 'h',
  37 => 'i',
  38 => 'j',
  39 => 'k',
  40 => 'l',
  41 => 'm',
  42 => 'n',
  43 => 'o',
  44 => 'p',
  45 => 'q',
  46 => 'r',
  47 => 's',
  48 => 't',
  49 => 'u',
  50 => 'v',
  51 => 'w',
  52 => 'x',
  53 => 'y',
  54 => 'z',
)), true)))))))))) && self::truthy((!self::truthy((self::truthy((($record->leaf ?? null) === ('cell_paragraph'))) && self::truthy((($this->groups['run'][0] ?? null) === ($record->start ?? null))) && self::truthy((($this->groups['blk'][1] ?? null) === ($record->end ?? null))) && self::truthy($this->variable('last_cell', $record)))))))) === false) {
            return false;
        }
        return true;
    };
    $functions['70f9475061a2aeb2'] = function (stdClass $record) : mixed {
        return $this->groups['blk'][0] ?? null;
    };
    $functions['65ce3883a3f2fd82'] = function (stdClass $record) : mixed {
        return $this->groups['blk'][1] ?? null;
    };

    return $functions;
};