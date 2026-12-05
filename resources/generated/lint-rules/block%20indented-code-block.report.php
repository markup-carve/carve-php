<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['d2b5784ee7ca98da'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->simpleRelatedField($record, 'line', 'start');
        $b = ' 	';
        return $this->binaryValue('skip_right', $a, $b, array (
  0 => 
  array (
    'f' => 'line.start',
  ),
  1 => ' 	',
), $record);
    };
    $functions['a0e71024017ed7a4'] = function (stdClass $record) use (&$functions): mixed {
        return rtrim(self::string($this->field('line.text', $record)), " \t");
    };
    $functions['e846ea232b5a6e7c'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->simpleRelatedField($record, 'line', 'start');
        $b = self::lengthValue($functions['a0e71024017ed7a4']($record));
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->simpleRelatedField($record, 'line', 'start'));
        $sum += self::integer(self::lengthValue($functions['a0e71024017ed7a4']($record)));
        return $sum;
    };

    return $functions;
};