<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['aace276fb6401b38'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['block'][0] ?? null;
    };
    $functions['237688d7abf8349a'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['marker'][1] ?? null;
    };
    $functions['842401e58b1a67fb'] = function (stdClass $record) use (&$functions): mixed {
        return self::string(self::sliceValue($this->field('text', $record), (self::integer($this->groups['block'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['block'][1] ?? null) - self::integer($record->start ?? null)), true)) . self::string(self::sliceValue($this->field('text', $record), (self::integer($this->groups['marker'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['marker'][1] ?? null) - self::integer($record->start ?? null)), true));
    };
    $functions['f0c26ced87ff776f'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['marker'][0] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['marker'][1] ?? null) - self::integer($record->start ?? null)))) : "";
    };
    $functions['b285a95c8c475938'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['block'][0] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['block'][1] ?? null) - self::integer($record->start ?? null)))) : "";
    };
    $functions['8522fe6c7cfaed81'] = function (stdClass $record) use (&$functions): mixed {
        $a = (self::integer($this->groups['block'][0] ?? null) - self::integer($record->start ?? null));
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer((self::integer($this->groups['block'][0] ?? null) - self::integer($record->start ?? null)));
        $sum += self::integer(1);
        return $sum;
    };
    $functions['a6826e7e68aa32d8'] = function (stdClass $record) use (&$functions): mixed {
        return self::string('{') . self::string(self::sliceValue($this->field('text', $record), (self::integer($this->groups['marker'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['marker'][1] ?? null) - self::integer($record->start ?? null)), true)) . self::string(' ') . self::string(self::sliceValue($this->field('text', $record), $functions['8522fe6c7cfaed81']($record), (self::integer((self::integer($this->groups['block'][1] ?? null) - self::integer($record->start ?? null))) - self::integer(1)), true)) . self::string('}');
    };

    return $functions;
};