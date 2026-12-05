<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['e752413f17b69b54'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->body ?? null;
        $b = '[^';
        return is_string($a) && str_starts_with($a, $b);
    };
    $functions['c682419ef5583cfc'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['def'][0] ?? null;
    };
    $functions['06104cb0843beeff'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['def'][1] ?? null;
    };
    $functions['1615fbb670637c84'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->body ?? null;
        $b = 1;
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer(self::lengthValue($record->body ?? null)) - self::integer(2)))) : "";
    };

    return $functions;
};