<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['1db2d4bc173770b1'] = function (stdClass $record) : mixed {
        $list = $this->field('node.children', $record);
        if (!is_array($list)) {
            return false;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if ((($this->simpleRelatedField($copy, 'item', 'type')) === ('soft_break'))) {
                return true;
            }
        }

        return false;
    };
    $functions['512bfcaa193a28a3'] = function (stdClass $record) : mixed {
        if (self::truthy(self::startsValue($this->field('text', $record), '/')) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['inline slash-emphasis-across-lines']['1db2d4bc173770b1']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};