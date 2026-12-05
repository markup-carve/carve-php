<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['35be09250f440f58'] = function (stdClass $record) use (&$functions): mixed {
        if (self::truthy((self::truthy((($this->simpleRelatedField($record, 'item_owner', 'type')) === ('list_item'))) && self::truthy(in_array($this->simpleRelatedField($record, 'parent', 'type'), self::set(array (
  0 => 'list_item',
  1 => 'admonition',
  2 => 'directive',
  3 => 'div',
  4 => 'figure_group',
)), true)))) === false) {
            return false;
        }
        if (self::truthy((self::truthy(in_array($record->type ?? null, self::set(array (
  0 => 'admonition',
  1 => 'block_quote',
  2 => 'code_block',
  3 => 'definition_list',
  4 => 'directive',
  5 => 'div',
  6 => 'figure_group',
  7 => 'heading',
  8 => 'line_block',
  9 => 'raw_block',
  10 => 'table',
  11 => 'thematic_break',
)), true)) || self::truthy($record->image_line ?? null) || self::truthy($record->attributed ?? null))) === false) {
            return false;
        }
        if (self::truthy(self::compareValue('gt', $this->field('opener_column', $record), $this->simpleRelatedField($record, 'item_owner', 'content_column'))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};