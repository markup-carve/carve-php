<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['291810815cf46cba'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(self::startsValue($this->field('text', $record), '{')) === true) {
            return true;
        }
        if (self::truthy(self::startsValue($this->field('text', $record), '={')) === true) {
            return true;
        }
        return false;
    };
    $functions['f5ca2b7fec0cc3a8'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(self::startsValue($this->field('text', $record), '=')) === false) {
            return false;
        }
        if (self::truthy((($record->group ?? null) !== ('table_head'))) === false) {
            return false;
        }
        return true;
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['13af0cbd5130fa68'] = function (stdClass $record) use (&$functions): mixed {
        return $record->end ?? null;
    };
    $functions['42d8bd38518ca529'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy((($this->field('node.span', $record)) === ('rowspan'))) ? '^' : '<';
    };
    $functions['68e18a0b50adc5c1'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy((($this->field('node.span', $record)) === ('rowspan'))) ? 'above it' : 'to its left';
    };

    return $functions;
};