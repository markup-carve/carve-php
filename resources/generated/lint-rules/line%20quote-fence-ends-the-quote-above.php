<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['ad44db462e43a042'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[ \\t]*(?<fence>::: >[\\s\\S]*?)[ \\t]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['f9fb2a6d63bafc1b'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('prev.text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\s*>', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'prev.text',
), $record));
        return true;
    };
    $functions['ea2751b7bd701276'] = function (stdClass $record) : mixed {
        if (self::truthy($this->generatedRuleCache['line quote-fence-ends-the-quote-above']['ad44db462e43a042']($record)) === false) {
            return false;
        }
        if (self::truthy($this->generatedRuleCache['line quote-fence-ends-the-quote-above']['f9fb2a6d63bafc1b']($record)) === false) {
            return false;
        }
        return true;
    };

    return $functions;
};