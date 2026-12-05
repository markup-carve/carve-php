<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['7e06acc9e33fac87'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($record->leaf ?? null) === ('definition_term'))) === true) {
            return true;
        }
        if (self::truthy(self::containsValue($this->field('ancestors', $record), 'definition_term')) === true) {
            return true;
        }
        if (self::truthy(self::containsValue($this->field('ancestors', $record), 'definition_description')) === true) {
            return true;
        }
        return false;
    };
    $functions['102d5790f14b8546'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_start ?? null;
    };
    $functions['1bb43a8acc2c8790'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_end ?? null;
    };

    return $functions;
};