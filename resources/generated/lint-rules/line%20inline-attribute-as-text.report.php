<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Generated;

use MarkupCarve\Carve\Utf8;
use stdClass;

/** Generated from spec/data/lint-model.json. Do not edit. */
return function (): array {
    $functions = [];
    $functions['88ba3708daf962da'] = function (stdClass $record) : mixed {
        return $record->attribute_scan_text ?? null;
    };
    $functions['b285a95c8c475938'] = function (stdClass $record) : mixed {
        $a = $this->field('text', $record);
        $b = (self::integer($this->groups['block'][0] ?? null) - self::integer($record->start ?? null));
        return is_string($a) ? self::slice($a, self::integer($b), self::integer((self::integer($this->groups['block'][1] ?? null) - self::integer($record->start ?? null)))) : "";
    };
    $functions['81e5083e770b815e'] = function (stdClass $record) : mixed {
        return $this->moreAttributeLine(array (
  'slice' => 
  array (
    0 => 
    array (
      'f' => 'text',
    ),
    1 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'block',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
    2 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'block',
          'at' => 'end',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
  ),
), $record, 'attribute_line');
    };
    $functions['c36883c67e1dbac1'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($this->field('text', $record), (self::integer($this->groups['block'][0] ?? null) - self::integer($record->start ?? null)), (self::integer($this->groups['block'][1] ?? null) - self::integer($record->start ?? null)), true);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\{ *\\}$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'slice' => 
  array (
    0 => 
    array (
      'f' => 'text',
    ),
    1 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'block',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
    2 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'block',
          'at' => 'end',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['5139ac1301db9992'] = function (stdClass $record) : mixed {
        $a = $this->groups['block'][0] ?? null;
        $b = 1;
        if ((is_float($a) && is_nan($a))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->groups['block'][0] ?? null);
        $sum += self::integer(1);
        return $sum;
    };
    $functions['80b1068c607a4622'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'inline',
  'types' => 
  array (
    0 => 'abbreviation',
    1 => 'autolink',
    2 => 'caption_number',
    3 => 'citation_group',
    4 => 'code',
    5 => 'comment',
    6 => 'critic_comment',
    7 => 'delete',
    8 => 'emphasis',
    9 => 'footnote_ref',
    10 => 'hard_break',
    11 => 'highlight',
    12 => 'image',
    13 => 'inline_extension',
    14 => 'inline_footnote',
    15 => 'insert',
    16 => 'link',
    17 => 'literal_inline',
    18 => 'math',
    19 => 'mention',
    20 => 'non_breaking_space',
    21 => 'raw_inline',
    22 => 'ruby',
    23 => 'small_caps',
    24 => 'smart_punctuation',
    25 => 'snippet_use',
    26 => 'span',
    27 => 'strike',
    28 => 'strong',
    29 => 'subscript',
    30 => 'superscript',
    31 => 'symbol',
    32 => 'tag',
    33 => 'text_run',
    34 => 'underline',
    35 => 'xref',
  ),
  'key' => 'end',
  'value' => 
  array (
    'match' => 'block',
  ),
  'before' => true,
  'from' => 
  array (
    'add' => 
    array (
      0 => 
      array (
        'match' => 'block',
      ),
      1 => 1,
    ),
  ),
  'field' => 'type',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->groups['block'][0] ?? null;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['b3b2af9254d49ce3'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'inline',
  'types' => 
  array (
    0 => 'autolink',
    1 => 'code',
    2 => 'critic_comment',
    3 => 'delete',
    4 => 'emphasis',
    5 => 'footnote_ref',
    6 => 'highlight',
    7 => 'image',
    8 => 'inline_extension',
    9 => 'inline_footnote',
    10 => 'insert',
    11 => 'link',
    12 => 'literal_inline',
    13 => 'math',
    14 => 'span',
    15 => 'strike',
    16 => 'strong',
    17 => 'subscript',
    18 => 'superscript',
    19 => 'symbol',
    20 => 'underline',
  ),
  'key' => 'end',
  'value' => 
  array (
    'match' => 'block',
  ),
  'before' => true,
  'from' => 
  array (
    'add' => 
    array (
      0 => 
      array (
        'match' => 'block',
      ),
      1 => 1,
    ),
  ),
  'field' => 'type',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->groups['block'][0] ?? null;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['aace276fb6401b38'] = function (stdClass $record) : mixed {
        return $this->groups['block'][0] ?? null;
    };
    $functions['e0979d1d6c22b1d3'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'inline',
  'types' => 
  array (
    0 => 'code',
    1 => 'comment',
    2 => 'critic_comment',
    3 => 'literal_inline',
    4 => 'math',
    5 => 'raw_inline',
  ),
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'match' => 'block',
  ),
  'field' => 'end',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['b0ec2c940cc3dfc3'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'inline',
  'types' => 
  array (
    0 => 'comment',
    1 => 'critic_comment',
    2 => 'delete',
    3 => 'emphasis',
    4 => 'highlight',
    5 => 'insert',
    6 => 'strike',
    7 => 'strong',
    8 => 'subscript',
    9 => 'superscript',
    10 => 'underline',
  ),
  'key' => 'start',
  'value' => 
  array (
    'match' => 'block',
  ),
  'before' => true,
  'from' => 
  array (
    'add' => 
    array (
      0 => 
      array (
        'match' => 'block',
      ),
      1 => 1,
    ),
  ),
  'field' => 'type',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->groups['block'][0] ?? null;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['ebec963f8e381c1d'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'inline',
  'types' => 
  array (
    0 => 'image',
    1 => 'link',
  ),
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'add' => 
    array (
      0 => 
      array (
        'match' => 'block',
      ),
      1 => 1,
    ),
  ),
  'field' => 'end',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['cb315f3340abb8a0'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'inline',
  'types' => 
  array (
    0 => 'image',
    1 => 'link',
  ),
  'key' => true,
  'value' => true,
  'before' => true,
  'from' => 
  array (
    'add' => 
    array (
      0 => 
      array (
        'match' => 'block',
      ),
      1 => 1,
    ),
  ),
  'field' => 'start',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => true;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['ac0c04801cd5a30c'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = (self::truthy(self::compareValue('ge', $this->generatedRuleCache['line inline-attribute-as-text']['cb315f3340abb8a0']($record), $record->start ?? null)) ? self::sliceValue($this->field('text', $record), (self::integer($this->generatedRuleCache['line inline-attribute-as-text']['cb315f3340abb8a0']($record)) - self::integer($record->start ?? null)), (self::integer($this->groups['block'][0] ?? null) - self::integer($record->start ?? null)), true) : self::sliceValue($this->field('text', $record), 0, (self::integer($this->groups['block'][0] ?? null) - self::integer($record->start ?? null)), true));
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('\\]\\([\\s\\S]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'if' => 
  array (
    0 => 
    array (
      'ge' => 
      array (
        0 => 
        array (
          'lookup' => 
          array (
            'over' => 'inline',
            'types' => 
            array (
              0 => 'image',
              1 => 'link',
            ),
            'key' => true,
            'value' => true,
            'before' => true,
            'from' => 
            array (
              'add' => 
              array (
                0 => 
                array (
                  'match' => 'block',
                ),
                1 => 1,
              ),
            ),
            'field' => 'start',
          ),
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
    1 => 
    array (
      'slice' => 
      array (
        0 => 
        array (
          'f' => 'text',
        ),
        1 => 
        array (
          'sub' => 
          array (
            0 => 
            array (
              'lookup' => 
              array (
                'over' => 'inline',
                'types' => 
                array (
                  0 => 'image',
                  1 => 'link',
                ),
                'key' => true,
                'value' => true,
                'before' => true,
                'from' => 
                array (
                  'add' => 
                  array (
                    0 => 
                    array (
                      'match' => 'block',
                    ),
                    1 => 1,
                  ),
                ),
                'field' => 'start',
              ),
            ),
            1 => 
            array (
              'f' => 'start',
            ),
          ),
        ),
        2 => 
        array (
          'sub' => 
          array (
            0 => 
            array (
              'match' => 'block',
            ),
            1 => 
            array (
              'f' => 'start',
            ),
          ),
        ),
      ),
    ),
    2 => 
    array (
      'slice' => 
      array (
        0 => 
        array (
          'f' => 'text',
        ),
        1 => 0,
        2 => 
        array (
          'sub' => 
          array (
            0 => 
            array (
              'match' => 'block',
            ),
            1 => 
            array (
              'f' => 'start',
            ),
          ),
        ),
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['e150d5ad3d4e299a'] = function (stdClass $record) : mixed {
        static $expr = null;
        static $site = null;
        static $valueOf = null;
        $expr ??= array (
  'over' => 'inline',
  'types' => 
  array (
    0 => 'autolink',
    1 => 'code',
    2 => 'critic_comment',
    3 => 'delete',
    4 => 'emphasis',
    5 => 'footnote_ref',
    6 => 'highlight',
    7 => 'image',
    8 => 'inline_extension',
    9 => 'inline_footnote',
    10 => 'insert',
    11 => 'link',
    12 => 'literal_inline',
    13 => 'math',
    14 => 'span',
    15 => 'strike',
    16 => 'strong',
    17 => 'subscript',
    18 => 'superscript',
    19 => 'symbol',
    20 => 'underline',
  ),
  'key' => 'end',
  'value' => 
  array (
    'match' => 'block',
  ),
  'before' => true,
  'from' => 
  array (
    'add' => 
    array (
      0 => 
      array (
        'match' => 'block',
      ),
      1 => 1,
    ),
  ),
  'field' => 'has_attrs',
);
        $site ??= self::lookupSite($expr, $this->vars);
        $valueOf ??= fn (stdClass $itemRecord): mixed => $this->groups['block'][0] ?? null;
        return $this->lookup($expr, $record, $site, $valueOf);
    };
    $functions['c44f7bc546a6cb02'] = function (stdClass $record) : mixed {
        if (self::truthy((!self::truthy((self::truthy($this->generatedRuleCache['line inline-attribute-as-text']['81e5083e770b815e']($record)) || self::truthy((self::truthy($this->generatedRuleCache['line inline-attribute-as-text']['c36883c67e1dbac1']($record)) && self::truthy((!self::truthy(in_array($this->generatedRuleCache['line inline-attribute-as-text']['80b1068c607a4622']($record), self::set(array (
  0 => 'abbreviation',
  1 => 'autolink',
  2 => 'caption_number',
  3 => 'citation_group',
  4 => 'code',
  5 => 'comment',
  6 => 'critic_comment',
  7 => 'delete',
  8 => 'emphasis',
  9 => 'footnote_ref',
  10 => 'hard_break',
  11 => 'highlight',
  12 => 'image',
  13 => 'inline_extension',
  14 => 'inline_footnote',
  15 => 'insert',
  16 => 'link',
  17 => 'literal_inline',
  18 => 'math',
  19 => 'mention',
  20 => 'non_breaking_space',
  21 => 'raw_inline',
  22 => 'ruby',
  23 => 'small_caps',
  24 => 'smart_punctuation',
  25 => 'snippet_use',
  26 => 'span',
  27 => 'strike',
  28 => 'strong',
  29 => 'subscript',
  30 => 'superscript',
  31 => 'symbol',
  32 => 'tag',
  33 => 'text_run',
  34 => 'underline',
  35 => 'xref',
)), true)))))))))) === false) {
            return false;
        }
        if (self::truthy((self::truthy(in_array($this->groups['block'][0] ?? null, self::set($record->unformed_bracket_pair_ends ?? null), true)) || self::truthy(in_array($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record), self::set(array (
  0 => 'autolink',
  1 => 'code',
  2 => 'critic_comment',
  3 => 'delete',
  4 => 'emphasis',
  5 => 'footnote_ref',
  6 => 'highlight',
  7 => 'image',
  8 => 'inline_extension',
  9 => 'inline_footnote',
  10 => 'insert',
  11 => 'link',
  12 => 'literal_inline',
  13 => 'math',
  14 => 'span',
  15 => 'strike',
  16 => 'strong',
  17 => 'subscript',
  18 => 'superscript',
  19 => 'symbol',
  20 => 'underline',
)), true)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::compareValue('gt', $this->generatedRuleCache['line inline-attribute-as-text']['e0979d1d6c22b1d3']($record), $this->groups['block'][0] ?? null)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(in_array($this->generatedRuleCache['line inline-attribute-as-text']['b0ec2c940cc3dfc3']($record), self::set(array (
  0 => 'comment',
  1 => 'critic_comment',
  2 => 'delete',
  3 => 'emphasis',
  4 => 'highlight',
  5 => 'insert',
  6 => 'strike',
  7 => 'strong',
  8 => 'subscript',
  9 => 'superscript',
  10 => 'underline',
)), true)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy(self::compareValue('gt', $this->generatedRuleCache['line inline-attribute-as-text']['ebec963f8e381c1d']($record), $this->groups['block'][1] ?? null)) && self::truthy($this->generatedRuleCache['line inline-attribute-as-text']['ac0c04801cd5a30c']($record)))))) === false) {
            return false;
        }
        if (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['e150d5ad3d4e299a']($record)) === (true))) === false) {
            return false;
        }
        return true;
    };
    $functions['e5fbc7a51148172c'] = function (stdClass $record) : mixed {
        if (self::truthy((!self::truthy((self::truthy($this->generatedRuleCache['line inline-attribute-as-text']['81e5083e770b815e']($record)) || self::truthy((self::truthy($this->generatedRuleCache['line inline-attribute-as-text']['c36883c67e1dbac1']($record)) && self::truthy((!self::truthy(in_array($this->generatedRuleCache['line inline-attribute-as-text']['80b1068c607a4622']($record), self::set(array (
  0 => 'abbreviation',
  1 => 'autolink',
  2 => 'caption_number',
  3 => 'citation_group',
  4 => 'code',
  5 => 'comment',
  6 => 'critic_comment',
  7 => 'delete',
  8 => 'emphasis',
  9 => 'footnote_ref',
  10 => 'hard_break',
  11 => 'highlight',
  12 => 'image',
  13 => 'inline_extension',
  14 => 'inline_footnote',
  15 => 'insert',
  16 => 'link',
  17 => 'literal_inline',
  18 => 'math',
  19 => 'mention',
  20 => 'non_breaking_space',
  21 => 'raw_inline',
  22 => 'ruby',
  23 => 'small_caps',
  24 => 'smart_punctuation',
  25 => 'snippet_use',
  26 => 'span',
  27 => 'strike',
  28 => 'strong',
  29 => 'subscript',
  30 => 'superscript',
  31 => 'symbol',
  32 => 'tag',
  33 => 'text_run',
  34 => 'underline',
  35 => 'xref',
)), true)))))))))) === false) {
            return false;
        }
        if (self::truthy((self::truthy(in_array($this->groups['block'][0] ?? null, self::set($record->unformed_bracket_pair_ends ?? null), true)) || self::truthy(in_array($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record), self::set(array (
  0 => 'autolink',
  1 => 'code',
  2 => 'critic_comment',
  3 => 'delete',
  4 => 'emphasis',
  5 => 'footnote_ref',
  6 => 'highlight',
  7 => 'image',
  8 => 'inline_extension',
  9 => 'inline_footnote',
  10 => 'insert',
  11 => 'link',
  12 => 'literal_inline',
  13 => 'math',
  14 => 'span',
  15 => 'strike',
  16 => 'strong',
  17 => 'subscript',
  18 => 'superscript',
  19 => 'symbol',
  20 => 'underline',
)), true)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(self::compareValue('gt', $this->generatedRuleCache['line inline-attribute-as-text']['e0979d1d6c22b1d3']($record), $this->groups['block'][0] ?? null)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy(in_array($this->generatedRuleCache['line inline-attribute-as-text']['b0ec2c940cc3dfc3']($record), self::set(array (
  0 => 'comment',
  1 => 'critic_comment',
  2 => 'delete',
  3 => 'emphasis',
  4 => 'highlight',
  5 => 'insert',
  6 => 'strike',
  7 => 'strong',
  8 => 'subscript',
  9 => 'superscript',
  10 => 'underline',
)), true)))) === false) {
            return false;
        }
        if (self::truthy((!self::truthy((self::truthy(self::compareValue('gt', $this->generatedRuleCache['line inline-attribute-as-text']['ebec963f8e381c1d']($record), $this->groups['block'][1] ?? null)) && self::truthy($this->generatedRuleCache['line inline-attribute-as-text']['ac0c04801cd5a30c']($record)))))) === false) {
            return false;
        }
        return true;
    };
    $functions['300ba00da7b6df89'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($record->attribute_scan_text ?? null, (self::integer($this->groups['block'][0] ?? null) - self::integer($record->start ?? null)), null, false);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^\\{(?:[^}"\'\\\\\\n]|"(?:[^"\\\\\\n]|\\\\[^\\n])*"|\'(?:[^\'\\\\\\n]|\\\\[^\\n])*\'|\\\\[^\\n])*(?:"(?:[^"\\\\\\n]|\\\\[^\\n])*\\\\?$|\'(?:[^\'\\\\\\n]|\\\\[^\\n])*\\\\?$)', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'slice' => 
  array (
    0 => 
    array (
      'f' => 'attribute_scan_text',
    ),
    1 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'block',
        ),
        1 => 
        array (
          'f' => 'start',
        ),
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['a6eeea384d86417f'] = function (stdClass $record) : mixed {
        static $pattern = null;
        $a = self::sliceValue($record->raw_body ?? null, (self::integer($this->groups['block'][0] ?? null) - self::integer($record->body_start ?? null)), null, false);
        if (!is_string($a)) {
            return false;
        }
        $pattern ??= self::pattern('^[^\\n]*(?<end_brace>\\})[^}\\n]*$', '');
        if (self::matchOne($pattern, $a, $parts, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1) {
            return false;
        }
        $this->saveGroups($parts, $this->textBase(array (
  'slice' => 
  array (
    0 => 
    array (
      'f' => 'raw_body',
    ),
    1 => 
    array (
      'sub' => 
      array (
        0 => 
        array (
          'match' => 'block',
        ),
        1 => 
        array (
          'f' => 'body_start',
        ),
      ),
    ),
  ),
), $record));
        return true;
    };
    $functions['deab968e2f84c286'] = function (stdClass $record) : mixed {
        $a = $this->groups['block'][0] ?? null;
        $b = (self::truthy($this->generatedRuleCache['line inline-attribute-as-text']['300ba00da7b6df89']($record)) ? (self::truthy($this->generatedRuleCache['line inline-attribute-as-text']['a6eeea384d86417f']($record)) ? $this->groups['end_brace'][1] ?? null : (self::integer($this->groups['block'][1] ?? null) - self::integer($this->groups['block'][0] ?? null))) : (self::integer($this->groups['block'][1] ?? null) - self::integer($this->groups['block'][0] ?? null)));
        if ((is_float($a) && is_nan($a)) || (is_float($b) && is_nan($b))) {
            return NAN;
        }
        $sum = 0;
        $sum += self::integer($this->groups['block'][0] ?? null);
        $sum += self::integer((self::truthy($this->generatedRuleCache['line inline-attribute-as-text']['300ba00da7b6df89']($record)) ? (self::truthy($this->generatedRuleCache['line inline-attribute-as-text']['a6eeea384d86417f']($record)) ? $this->groups['end_brace'][1] ?? null : (self::integer($this->groups['block'][1] ?? null) - self::integer($this->groups['block'][0] ?? null))) : (self::integer($this->groups['block'][1] ?? null) - self::integer($this->groups['block'][0] ?? null))));
        return $sum;
    };
    $functions['c717c6aebdaf6766'] = function (stdClass $record) : mixed {
        return self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('autolink'))) ? 'an autolink' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('code'))) ? 'a code span' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('critic_comment'))) ? 'an editorial comment' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('delete'))) ? 'a delete span' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('emphasis'))) ? 'an emphasis span' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('footnote_ref'))) ? 'a footnote reference' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('highlight'))) ? 'a highlight span' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('image'))) ? 'an image' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('inline_extension'))) ? 'an inline extension' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('inline_footnote'))) ? 'an inline footnote' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('insert'))) ? 'an insert span' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('link'))) ? 'a link' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('literal_inline'))) ? 'a literal-text span' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('math'))) ? 'a math span' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('span'))) ? 'a span' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('strike'))) ? 'a strike span' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('strong'))) ? 'a strong span' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('subscript'))) ? 'a subscript span' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('superscript'))) ? 'a superscript span' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('symbol'))) ? 'a symbol' : (self::truthy((($this->generatedRuleCache['line inline-attribute-as-text']['b3b2af9254d49ce3']($record)) === ('underline'))) ? 'an underline span' : 'a span'))))))))))))))))))));
    };

    return $functions;
};