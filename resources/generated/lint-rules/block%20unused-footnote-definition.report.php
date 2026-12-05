<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['f47f84805dad6fe6'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('text', $record);
    };
    $functions['64401c30b4863e10'] = function (stdClass $record) use (&$functions): mixed {
        return self::string('[^') . self::string($this->field('node.key', $record)) . self::string(']');
    };
    $functions['8d2e8c84f134f4e3'] = function (stdClass $record) use (&$functions): mixed {
        return $this->valueIndexOf(array (
  'index_of' => 
  array (
    0 => 
    array (
      'f' => 'text',
    ),
    1 => 
    array (
      'concat' => 
      array (
        0 => '[^',
        1 => 
        array (
          'f' => 'node.key',
        ),
        2 => ']',
      ),
    ),
  ),
), $record);
    };
    $functions['b0ae48612844bd69'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->start ?? null;
        $b = $this->variable('at', $record);
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($record->start ?? null);
        $sum += self::integer($this->variable('at', $record));
        return $sum;
    };
    $functions['7f2237442ddb5f5c'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->start ?? null;
        $b = $this->variable('at', $record);
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($record->start ?? null);
        $sum += self::integer($this->variable('at', $record));
        $sum += self::integer(self::lengthValue($functions['64401c30b4863e10']($record)));
        return $sum;
    };
    $functions['2956ac81d36a217f'] = function (stdClass $record) use (&$functions): mixed {
        return $this->field('node.key', $record);
    };

    return $functions;
};