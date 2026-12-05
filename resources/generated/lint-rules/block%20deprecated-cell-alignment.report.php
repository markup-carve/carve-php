<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['0dd7c0abffdf94d4'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->groups['block'][0] ?? null;
        $b = $this->groups['block'][1] ?? null;
        return $a !== $b;
    };
    $functions['aa29cfa134578c7c'] = function (stdClass $record) use (&$functions): mixed {
        return self::string('{') . self::string(self::sliceValue($this->field('text', $record), (self::integer($this->groups['mark'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['mark'][1] ?? null) - self::integer($record->start ?? null)), true)) . self::string(' ') . self::string(self::sliceValue($this->field('text', $record), (self::integer($this->groups['block'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['block'][1] ?? null) - self::integer($record->start ?? null)), true)) . self::string('}');
    };
    $functions['1bb90306dd600a6f'] = function (stdClass $record) use (&$functions): mixed {
        return self::string('{') . self::string(self::sliceValue($this->field('text', $record), (self::integer($this->groups['mark'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['mark'][1] ?? null) - self::integer($record->start ?? null)), true)) . self::string('}');
    };
    $functions['9917ac59602e6207'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['prefix'][0] ?? null;
    };
    $functions['78fe40ef80ad91c3'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['prefix'][1] ?? null;
    };
    $functions['bc8dec55fd6db9a3'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['prefix'][0] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['prefix'][1] ?? null) - self::integer($record->start ?? null)))) : "";
    };

    return $functions;
};