<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['99ee61bf4532485b'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('\\|\\s*(?<cell>\\{\\s*[^%}\\s][^|]*\\})\\s*\\|[^|]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['98bdaa6b54e70f10'] = function (stdClass $record) : mixed {
        return $this->field('node.children.-1.children.0.children.0.value', $record);
    };
    $functions['000e872f0c9f398e'] = function (stdClass $record) : mixed {
        return $this->moreAttributeLine(array (
  'f' => 'node.children.-1.children.0.children.0.value',
), $record, 'attribute_line');
    };
    $functions['230f0a34393671d5'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->source_format ?? null) === ('pipe'))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->field('node.children.-1.attrs', $record) !== null))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block table-row-attribute-as-cell']['99ee61bf4532485b']($record)) === false) {
            return false;
        }
        if (self::truthy($this->field('node.children.-1.children.0.children.0.value', $record) !== null) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->field('node.children.-1.children.0.children.1', $record) !== null))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block table-row-attribute-as-cell']['000e872f0c9f398e']($record)) === false) {
            return false;
        }
        if (self::truthy(self::containsValue(self::sliceValue($this->field('text', $record), (self::integer($this->groups['cell'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['cell'][1] ?? null) - self::integer($record->start ?? null)), true), $this->field('node.children.-1.children.0.children.0.value', $record))) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};