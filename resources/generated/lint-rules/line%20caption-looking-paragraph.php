<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['755aed57c2a0fdb1'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $record->body ?? null;
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?:\\*?[ \\t]*(?:Caption|Table|Tabelle|Figure|Image)(?:[ \\t]+\\d+)?[ \\t]*:|:[ \\t]+[^ \\t])', 'i');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'body',
), $record));
        return true;
    };
    $functions['d08827fd5561da20'] = function (stdClass $record) : mixed {
        if (self::truthy((($record->leaf ?? null) === ('paragraph'))) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line caption-looking-paragraph']['755aed57c2a0fdb1']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};