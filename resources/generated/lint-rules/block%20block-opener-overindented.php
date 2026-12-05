<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['00cbcf670474d955'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((!self::truthy($this->field('after_quote_mark', $record)))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('gt', $this->field('mark_column', $record), $this->variable('warning_column', $record))) === false) {
            return false;
        }
        if (self::truthy((($this->simpleRelatedField($record, 'item_owner', 'type')) !== ('list_item'))) === false) {
            return false;
        }
        return true;
    };
    $functions['43569d0303529ab0'] = function (stdClass $record) use (&$functions): mixed {
        $a = $this->simpleRelatedField($record, 'owner', 'marker_column');
        $b = 2;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->simpleRelatedField($record, 'owner', 'marker_column'));
        $sum += self::integer(2);
        return $sum;
    };
    $functions['1c5554657025e17d'] = function (stdClass $record) use (&$functions): mixed {
        return self::truthy((($this->simpleRelatedField($record, 'owner', 'type')) === ('footnote'))) ? (self::truthy((($this->simpleRelatedField($record, 'line', 'number')) === ($this->simpleRelatedField($record, 'owner', 'start_line')))) ? $this->simpleRelatedField($record, 'owner', 'content_column') : $functions['43569d0303529ab0']($record)) : $this->simpleRelatedField($record, 'owner', 'content_column');
    };

    return $functions;
};