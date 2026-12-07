<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['03ad9c13d4157b62'] = function (stdClass $record) : mixed {
        $list = $this->field('item.children', $record);
        if (!is_array($list)) {
            return false;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if ((($this->simpleRelatedField($copy, 'item', 'type')) === ('caption_number'))) {
                return true;
            }
        }

        return false;
    };
    $functions['974759aed5cb985b'] = function (stdClass $record) : mixed {
        $list = $this->field('node.caption.children', $record);
        if (!is_array($list)) {
            return false;
        }
        $found = 0;
        foreach (array_slice($list, 0) as $item) {
            $copy = clone $record;
            $copy->item = $item;
            if ($this->generatedRuleCache['block figure-group-panel-number']['03ad9c13d4157b62']($copy)) {
                return true;
            }
        }

        return false;
    };
    $functions['c8efc7f6065f397d'] = function (stdClass $record) : mixed {
        if (self::truthy((($this->simpleRelatedField($record, 'parent', 'type')) === ('figure_group'))) === false) {
            return false;
        }
        if (self::truthy((($record->type ?? null) !== ('figure_group'))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block figure-group-panel-number']['974759aed5cb985b']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};