<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['d156a73c3ba318f2'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($this->field('node.children.0.children.0.value', $record)) === ('<'))) === false) {
            return false;
        }
        if (self::truthy((($record->index ?? null) === (0))) === false) {
            return false;
        }
        return true;
    };
    $functions['06ef97a12d71cc6c'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('node.children.0.children.0.value', $record);
        $b = '<';
        return $a === $b;
    };
    $functions['cf755176305fb73c'] = function (stdClass $record) use (&$functions): mixed {
        $a = $record->row_index ?? null;
        $b = 0;
        return $a === $b;
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };

    return $functions;
};