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
    $functions['b8d49b8299a01dd3'] = function (stdClass $record) use (&$functions): mixed {
        return $this->groups['block'][1] ?? null;
    };
    $functions['a97a258d85d82f7d'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->field('last_line.text', $record);
        $b = (self::integer($this->groups['block'][0] ?? null) - self::integer($this->simpleRelatedField($record, 'last_line', 'start')));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['block'][1] ?? null) - self::integer($this->simpleRelatedField($record, 'last_line', 'start'))))) : "";
    };

    return $functions;
};