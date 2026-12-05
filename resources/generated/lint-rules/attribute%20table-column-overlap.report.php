<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['b9b818f16d0e4ad7'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy((($record->key ?? null) === ('aligns'))) ? $this->simpleRelatedField($record, 'owner', 'align_overlap') : (self::truthy((($record->key ?? null) === ('valigns'))) ? $this->simpleRelatedField($record, 'owner', 'valign_overlap') : '');
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) use (&$functions): mixed {
        return $record->start ?? null;
    };
    $functions['8a18f639cc8645b2'] = function (stdClass $record) use (&$functions): mixed {
        return $record->key_end ?? null;
    };
    $functions['64238c6208683931'] = function (stdClass $record) use (&$functions): mixed {
        $a = (self::truthy((($record->key ?? null) === ('aligns'))) ? $this->simpleRelatedField($record, 'owner', 'align_overlap') : (self::truthy((($record->key ?? null) === ('valigns'))) ? $this->simpleRelatedField($record, 'owner', 'valign_overlap') : ''));
        $b = $this->groups['n'][0] ?? null;
        return is_string($a) ? self::slice($a, self::integer($b), self::integer($this->groups['n'][1] ?? null)) : "";
    };

    return $functions;
};