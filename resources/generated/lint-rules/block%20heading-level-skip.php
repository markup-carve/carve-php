<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['7c9f5aeae855c2ee'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->variable('previous', $record);
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->variable('previous', $record));
        $sum += self::integer(1);
        return $sum;
    };
    $functions['e5450b6f1176d294'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('node.level', $record);
        $b = $functions['7c9f5aeae855c2ee']($record);
        return $a !== null && $b !== null && $a > $b;
    };
    $functions['2eb8558da413240a'] = function (stdClass $record) use (&$functions): mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'block',
  'types' => 
  array (
    0 => 'heading',
  ),
  'before' => true,
  'field' => 'node.level',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= null;
        return $this->lookup($expr, $record, $site, $valueOf);
    };

    return $functions;
};