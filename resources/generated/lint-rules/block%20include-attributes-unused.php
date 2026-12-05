<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['a2d34b737050c900'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy($this->field('node.attrs', $record) !== null) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->field('node.options.code', $record) !== null))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};