<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['ebf783913cf8e491'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy(self::startsValue($record->body ?? null, ':::')) === false) {
            return false;
        }
        if (self::truthy((($record->shape ?? null) === ('div_bare_run'))) === false) {
            return false;
        }
        if (self::truthy($this->field('open_colon.0', $record) !== null) === false) {
            return false;
        }
        if (self::truthy((($this->field('open_colon.0.width', $record)) !== (self::lengthValue($record->body ?? null)))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};