<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['e28a9c12589f8c55'] = function (stdClass $record) : mixed {
        $list = $this->field('node.children', $record);
        if (!is_array($list)) {
            return 0;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if ((self::truthy((($this->simpleRelatedField($copy, 'item', 'type')) === ('table'))) || self::truthy((self::truthy((($this->simpleRelatedField($copy, 'item', 'type')) !== ('figure_group'))) && self::truthy($this->field('item.caption', $copy) !== null))))) {
                $found++;
            }
        }

        return $found;
    };
    $functions['f86e896cc2bca884'] = function (stdClass $record) : mixed {
        $a = $this->generatedRuleCache['block figure-group-single-panel']['e28a9c12589f8c55']($record);
        $b = 1;
        return $a === $b;
    };

    return $functions;
};