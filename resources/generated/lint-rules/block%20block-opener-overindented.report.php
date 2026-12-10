<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['43569d0303529ab0'] = function (stdClass $record) : mixed {
        $a = $this->simpleRelatedField($record, 'owner', 'marker_column');
        $b = 2;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->simpleRelatedField($record, 'owner', 'marker_column'));
        $sum += self::integer(2);
        return $sum;
    };
    $functions['1c5554657025e17d'] = function (stdClass $record) : mixed {
        return self::truthy((($this->simpleRelatedField($record, 'owner', 'type')) === ('footnote'))) ? (self::truthy((($this->simpleRelatedField($record, 'line', 'number')) === ($this->simpleRelatedField($record, 'owner', 'start_line')))) ? $this->simpleRelatedField($record, 'owner', 'content_column') : $this->generatedRuleCache['block block-opener-overindented']['43569d0303529ab0']($record)) : $this->simpleRelatedField($record, 'owner', 'content_column');
    };
    $functions['01e53e0af86f53d0'] = function (stdClass $record) : mixed {
        return $record->opener_start ?? null;
    };
    $functions['dfbcc1e7e6508e7e'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = $this->field('opener_text', $record);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^(?<mark>#+|=+|:+|`+|~+|\\*+|-+|_+)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'f' => 'opener_text',
), $record));
        return true;
    };
    $functions['ed840aa1b1099174'] = function (stdClass $record) : mixed {
        $a = $record->opener_start ?? null;
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($record->opener_start ?? null);
        $sum += self::integer(1);
        return $sum;
    };
    $functions['c357fd6093a94625'] = function (stdClass $record) : mixed {
        return self::truthy($this->generatedRuleCache['block block-opener-overindented']['dfbcc1e7e6508e7e']($record)) ? $this->groups['mark'][1] ?? null : $this->generatedRuleCache['block block-opener-overindented']['ed840aa1b1099174']($record);
    };
    $functions['8df17de04dce3e8b'] = function (stdClass $record) : mixed {
        return str_replace('_', ' ', self::string($record->type ?? null));
    };
    $functions['bf2466c4318a9656'] = function (stdClass $record) : mixed {
        return self::truthy((($record->type ?? null) === ('block_quote'))) ? 'quote' : (self::truthy(in_array($record->type ?? null, self::set(array (
  0 => 'admonition',
  1 => 'directive',
  2 => 'div',
  3 => 'figure_group',
)), true)) ? 'div' : $this->generatedRuleCache['block block-opener-overindented']['8df17de04dce3e8b']($record));
    };
    $functions['998b4fd817466047'] = function (stdClass $record) : mixed {
        $a = $this->field('mark_column', $record);
        $b = $this->variable('warning_column', $record);
        return self::integer($a) - self::integer($b);
    };
    $functions['314a399efb8be2d5'] = function (stdClass $record) : mixed {
        return self::truthy((((self::integer($this->field('mark_column', $record)) - self::integer($this->variable('warning_column', $record)))) === (1))) ? 'column' : 'columns';
    };
    $functions['235643efdd6f38eb'] = function (stdClass $record) : mixed {
        return self::truthy((($this->simpleRelatedField($record, 'owner', 'type')) === ('document'))) ? 'the document' : (self::truthy((($this->simpleRelatedField($record, 'owner', 'type')) === ('block_quote'))) ? 'its block quote' : (self::truthy((($this->simpleRelatedField($record, 'owner', 'type')) === ('footnote'))) ? 'its footnote body' : (self::truthy((($this->simpleRelatedField($record, 'owner', 'type')) === ('definition_description'))) ? 'its description' : 'its fenced container')));
    };

    return $functions;
};