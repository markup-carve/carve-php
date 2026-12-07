<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['3d048cfdbfb5f9f1'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('opener_text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^:{3,}[ \\t]*footnotes(?:[ \\t]|$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'opener_text',
), $record));
        return true;
    };
    $functions['e3ce5a38d298f2d3'] = function (stdClass $record) : mixed {
        if (self::truthy((!self::truthy((($this->simpleRelatedField($record, 'parent', 'type')) === ('document'))))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block footnotes-placement-in-container']['3d048cfdbfb5f9f1']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};