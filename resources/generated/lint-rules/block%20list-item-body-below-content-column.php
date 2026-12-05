<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['52a94bbb44171875'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((($this->simpleRelatedField($record, 'parent', 'type')) === ('list_item'))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('ge', $record->index ?? null, 1)) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('gt', $this->field('column', $record), $this->simpleRelatedField($record, 'parent', 'marker_column'))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('lt', $this->field('column', $record), $this->simpleRelatedField($record, 'parent', 'content_column'))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};