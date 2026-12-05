<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['102d5790f14b8546'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_start ?? null;
    };
    $functions['1bb43a8acc2c8790'] = function (stdClass $record) use (&$functions): mixed {
        return $record->body_end ?? null;
    };
    $functions['31b437b364a228ad'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy((($record->leaf ?? null) === ('definition_term'))) ? 'term' : (self::truthy((($record->leaf ?? null) === ('line'))) ? 'line-block line' : $record->leaf ?? null);
    };

    return $functions;
};