<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['133696d0db563151'] = function (stdClass $record) : mixed {
        return $this->moreRun('id_extensions', $record, 'run');
    };
    $functions['e28136d7574f4716'] = function (stdClass $record) : mixed {
        return $this->variable('fragment', $record);
    };
    $functions['760e83df35eb5262'] = function (stdClass $record) : mixed {
        return $this->moreFold(array (
  'v' => 'fragment',
), $record, 'fold');
    };
    $functions['9165b42534a14f42'] = function (stdClass $record) : mixed {
        return self::truthy($this->simpleRelatedField($record, 'item', 'rendered')) ? $this->simpleRelatedField($record, 'item', 'id') : false;
    };
    $functions['086ef2724108b743'] = function (stdClass $record) : mixed {
        return $this->simpleRelatedField($record, 'item', 'rendered');
    };
    $functions['9480caf70d589835'] = function (stdClass $record) : mixed {
        return $this->simpleRelatedField($record, 'item', 'id');
    };
    $functions['54bebb2a298d4248'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'id',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'f' => 'item.rendered',
      ),
      1 => 
      array (
        'f' => 'item.id',
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'v' => 'fragment',
  ),
  'field' => 'index',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->variable('fragment', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['7bcd6dea206ecf91'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'id',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'f' => 'item.rendered',
      ),
      1 => 
      array (
        'f' => 'item.id',
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'v' => 'decoded',
  ),
  'field' => 'index',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->variable('decoded', $itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['273305bd117be8a6'] = function (stdClass $record) : mixed {
        if (self::truthy(self::startsValue($this->field('node.href', $record), '#')) === false) {
            return false;
        }
        if (self::truthy(((self::lengthValue($this->generatedRuleCache['inline broken-fragment-link']['133696d0db563151']($record))) === (0))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((($this->variable('fragment', $record)) === (''))))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((($this->generatedRuleCache['inline broken-fragment-link']['760e83df35eb5262']($record)) === ('top'))))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::compareValue('ge', $this->generatedRuleCache['inline broken-fragment-link']['54bebb2a298d4248']($record), 0)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::compareValue('ge', $this->generatedRuleCache['inline broken-fragment-link']['7bcd6dea206ecf91']($record), 0)))) === false) {
            return false;
        }
        return true;
    };
    $functions['1ce537cddcf589e5'] = function (stdClass $record) : mixed {
        return $this->field('node.href', $record);
    };
    $functions['f5b44d775c65994f'] = function (stdClass $record) : mixed {
        return $this->valueIndexOf(array (
  'index_of' => 
  array (
    0 => 
    array (
      'f' => 'node.href',
    ),
    1 => ':~:',
  ),
), $record);
    };
    $functions['f2eb6d6a221659e5'] = function (stdClass $record) : mixed {
        $a = $this->field('node.href', $record);
        $b = 1;
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::truthy(self::compareValue('ge', $this->generatedRuleCache['inline broken-fragment-link']['f5b44d775c65994f']($record), 0)) ? $this->generatedRuleCache['inline broken-fragment-link']['f5b44d775c65994f']($record) : self::lengthValue($this->field('node.href', $record))))) : "";
    };
    $functions['3172a9b45d12ac03'] = function (stdClass $record) : mixed {
        return $this->morePercentDecode(array (
  'v' => 'fragment',
), $record, 'percent_decode');
    };
    $functions['1906cb6a9a979bdf'] = function (stdClass $record) : mixed {
        return $this->moreNfc(array (
  'f' => 'item.id',
), $record, 'nfc');
    };
    $functions['d9310517ddc9e0a5'] = function (stdClass $record) : mixed {
        return $this->moreNfc(array (
  'v' => 'fragment',
), $record, 'nfc');
    };
    $functions['cc62ee477675cca2'] = function (stdClass $record) : mixed {
        return $this->moreFold(array (
  'f' => 'item.id',
), $record, 'fold');
    };
    $functions['bc909b5bef1eddcf'] = function (stdClass $record) : mixed {
        return self::truthy((self::truthy($this->simpleRelatedField($record, 'item', 'rendered')) && self::truthy((($this->generatedRuleCache['inline broken-fragment-link']['1906cb6a9a979bdf']($record)) !== ($this->generatedRuleCache['inline broken-fragment-link']['d9310517ddc9e0a5']($record)))))) ? $this->generatedRuleCache['inline broken-fragment-link']['cc62ee477675cca2']($record) : false;
    };
    $functions['99cf4200fbe2dd0e'] = function (stdClass $record) : mixed {
        if (self::truthy($this->simpleRelatedField($record, 'item', 'rendered')) === false) {
            return false;
        }
        if (self::truthy((($this->generatedRuleCache['inline broken-fragment-link']['1906cb6a9a979bdf']($record)) !== ($this->generatedRuleCache['inline broken-fragment-link']['d9310517ddc9e0a5']($record)))) === false) {
            return false;
        }
        return true;
    };
    $functions['7e9f9ad5f8aae20f'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'id',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'all' => 
        array (
          0 => 
          array (
            'f' => 'item.rendered',
          ),
          1 => 
          array (
            'ne' => 
            array (
              0 => 
              array (
                'nfc' => 
                array (
                  'f' => 'item.id',
                ),
              ),
              1 => 
              array (
                'nfc' => 
                array (
                  'v' => 'fragment',
                ),
              ),
            ),
          ),
        ),
      ),
      1 => 
      array (
        'fold' => 
        array (
          'f' => 'item.id',
        ),
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'fold' => 
    array (
      'v' => 'fragment',
    ),
  ),
  'field' => 'index',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->generatedRuleCache['inline broken-fragment-link']['760e83df35eb5262']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['9859977597d133d0'] = function (stdClass $record) : mixed {
        return $this->variable('decoded', $record);
    };
    $functions['feb61b71f2e2643a'] = function (stdClass $record) : mixed {
        return $this->moreNfc(array (
  'v' => 'decoded',
), $record, 'nfc');
    };
    $functions['52f373c4f5be6ce4'] = function (stdClass $record) : mixed {
        return self::truthy((self::truthy($this->simpleRelatedField($record, 'item', 'rendered')) && self::truthy((($this->generatedRuleCache['inline broken-fragment-link']['1906cb6a9a979bdf']($record)) !== ($this->generatedRuleCache['inline broken-fragment-link']['feb61b71f2e2643a']($record)))))) ? $this->generatedRuleCache['inline broken-fragment-link']['cc62ee477675cca2']($record) : false;
    };
    $functions['48c21b24d5926c59'] = function (stdClass $record) : mixed {
        if (self::truthy($this->simpleRelatedField($record, 'item', 'rendered')) === false) {
            return false;
        }
        if (self::truthy((($this->generatedRuleCache['inline broken-fragment-link']['1906cb6a9a979bdf']($record)) !== ($this->generatedRuleCache['inline broken-fragment-link']['feb61b71f2e2643a']($record)))) === false) {
            return false;
        }
        return true;
    };
    $functions['9e01725277136ac5'] = function (stdClass $record) : mixed {
        return $this->moreFold(array (
  'v' => 'decoded',
), $record, 'fold');
    };
    $functions['4e4fd0dbfc80168d'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'id',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'all' => 
        array (
          0 => 
          array (
            'f' => 'item.rendered',
          ),
          1 => 
          array (
            'ne' => 
            array (
              0 => 
              array (
                'nfc' => 
                array (
                  'f' => 'item.id',
                ),
              ),
              1 => 
              array (
                'nfc' => 
                array (
                  'v' => 'decoded',
                ),
              ),
            ),
          ),
        ),
      ),
      1 => 
      array (
        'fold' => 
        array (
          'f' => 'item.id',
        ),
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'fold' => 
    array (
      'v' => 'decoded',
    ),
  ),
  'field' => 'index',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->generatedRuleCache['inline broken-fragment-link']['9e01725277136ac5']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['fd3c96803d06b5b1'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'id',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'all' => 
        array (
          0 => 
          array (
            'f' => 'item.rendered',
          ),
          1 => 
          array (
            'ne' => 
            array (
              0 => 
              array (
                'nfc' => 
                array (
                  'f' => 'item.id',
                ),
              ),
              1 => 
              array (
                'nfc' => 
                array (
                  'v' => 'fragment',
                ),
              ),
            ),
          ),
        ),
      ),
      1 => 
      array (
        'fold' => 
        array (
          'f' => 'item.id',
        ),
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'fold' => 
    array (
      'v' => 'fragment',
    ),
  ),
  'field' => 'id',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->generatedRuleCache['inline broken-fragment-link']['760e83df35eb5262']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['73c5688eeddb4103'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'id',
  'key' => 
  array (
    'if' => 
    array (
      0 => 
      array (
        'all' => 
        array (
          0 => 
          array (
            'f' => 'item.rendered',
          ),
          1 => 
          array (
            'ne' => 
            array (
              0 => 
              array (
                'nfc' => 
                array (
                  'f' => 'item.id',
                ),
              ),
              1 => 
              array (
                'nfc' => 
                array (
                  'v' => 'decoded',
                ),
              ),
            ),
          ),
        ),
      ),
      1 => 
      array (
        'fold' => 
        array (
          'f' => 'item.id',
        ),
      ),
      2 => false,
    ),
  ),
  'value' => 
  array (
    'fold' => 
    array (
      'v' => 'decoded',
    ),
  ),
  'field' => 'id',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->generatedRuleCache['inline broken-fragment-link']['9e01725277136ac5']($itemRecord);
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['da52c1eb6f41ec34'] = function (stdClass $record) : mixed {
        return self::truthy((self::truthy(self::compareValue('ge', $this->variable('as_written', $record), 0)) && self::truthy((self::truthy((!self::truthy(self::compareValue('ge', $this->variable('as_decoded', $record), 0)))) || self::truthy(self::compareValue('le', $this->variable('as_written', $record), $this->variable('as_decoded', $record))))))) ? $this->generatedRuleCache['inline broken-fragment-link']['fd3c96803d06b5b1']($record) : (self::truthy(self::compareValue('ge', $this->variable('as_decoded', $record), 0)) ? $this->generatedRuleCache['inline broken-fragment-link']['73c5688eeddb4103']($record) : '');
    };

    return $functions;
};