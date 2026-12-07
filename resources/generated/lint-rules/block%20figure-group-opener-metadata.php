<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['5156a583a403d276'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('line.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[ \\t]*::: figure ', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'line.text',
), $record));
        return true;
    };
    $functions['69ab2c7b942a1fcf'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('line.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('["\\[]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'line.text',
), $record));
        return true;
    };
    $functions['7c5b87ffa74d5f7f'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['block figure-group-opener-metadata']['5156a583a403d276']($record)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['block figure-group-opener-metadata']['69ab2c7b942a1fcf']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};