<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['8b7fec96f77ab569'] = function (stdClass $record) : bool {
        static $pattern = null;
        $a = $this->field('text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^>[0-9]', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'text',
), $record));
        return true;
    };
    $functions['d7facb36dd2a86c1'] = function (stdClass $record) : mixed {
        if (self::truthy(in_array($record->leaf ?? null, self::set('text_leaves'), true)) === false) {
            return false;
        }
        if (self::truthy((!self::truthy($this->generatedRuleCache['line blockquote-marker-without-space']['8b7fec96f77ab569']($record)))) === false) {
            return false;
        }
        return true;
    };
    $functions['c0272f3f7e6e1328'] = function (stdClass $record) : mixed {
        return $record->start ?? null;
    };
    $functions['355c3756b4ffbc9f'] = function (stdClass $record) : mixed {
        $a = $record->body_start ?? null;
        $b = self::lengthValue($record->raw_body ?? null);
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($record->body_start ?? null);
        $sum += self::integer(self::lengthValue($record->raw_body ?? null));
        return $sum;
    };
    $functions['23149169ea41546a'] = function (stdClass $record) : mixed {
        $a = $record->raw_body ?? null;
        $b = 1;
        return is_string($a) ? self::slice($a, self::integer($b), null) : "";
    };
    $functions['47d887a888c79322'] = function (stdClass $record) : mixed {
        $a = $record->leaf ?? null;
        $b = 'frontmatter';
        return $a === $b;
    };

    return $functions;
};