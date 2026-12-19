<?php

declare(strict_types=1);

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\NodeType;

require_once __DIR__ . '/../src/Ast/Enum/CommentForm.php';
require_once __DIR__ . '/../src/Ast/Enum/RefForm.php';

/**
 * Compile the writer-only candidate filters separately from complete reader
 * syntax. Reject changes to a strategy the corresponding PHP pass relies on.
 */
trait WriterPositionGenerator
{
    public function positions(): string
    {
        $positions = $this->data('writer-repairs')->child('positions');
        $probes = $positions->child('probes');
        $certificates = $positions->child('certificates');
        $spelling = $positions->child('spelling');
        $recovery = $positions->child('recovery');
        if ($probes->text('use') !== 'optional_candidate_filters_only'
            || $certificates->text('use') !== 'optional_candidate_filters_only') {
            throw new UnexpectedValueException('Writer probes must still require verification');
        }

        return $this->header('WriterPositions')
            . $this->spellings($spelling, $probes->child('include_option'))
            . $this->ownership($positions->child('ownership'))
            . $this->braceProbes($probes->child('brace'), $positions->child('rescue'))
            . $this->bracketProbes($probes->child('bracket'))
            . $this->edgeProbes($probes->child('edge'))
            . $this->lineProbes($probes->child('line'))
            . $this->lintPositions($positions->child('lint'))
            . $this->certificates($certificates)
            . rtrim($this->recovery($recovery)) . "\n}\n";
    }

    private function spellings(WriterSyntaxRow $row, WriterSyntaxRow $options): string
    {
        $padding = $row->child('label_padding_before');
        $sigil = $row->text('snippet_sigil');
        $first = $row->ascii('snippet_name_first');
        $rest = $first . $row->ascii('snippet_name_rest_extra');
        $quote = $row->text('output_quote');
        $brace = $this->data('attribute-block')->child('block')->text('opener');
        if ($options->text('stored_quote') !== 'output_quote' || !$options->flag('quote_empty')) {
            throw new UnexpectedValueException('Unsupported include option spelling');
        }

        return $this->character('SNIPPET_SIGIL', $sigil)
            . $this->constant('SNIPPET_OPEN', $brace . $sigil)
            . $this->constant('SNIPPET_FIRST', $first)
            . $this->constant('SNIPPET_REST', $rest)
            . $this->constant('SNIPPET_UNITS', ' ' . $sigil . $rest)
            . $this->constant('HEADING', $row->text('heading_mark'))
            . $this->constant('OUTPUT_QUOTE', $quote)
            . $this->constant('REFERENCE_PADDING', array_fill_keys($padding->strings('reference'), true))
            . $this->constant('DEFINITION_PADDING', array_fill_keys($padding->strings('definition'), true))
            . $this->constant('QUALIFIED_NAME_SEPARATOR', $row->text('qualified_name_separator'))
            . $this->constant('EMAIL_LABEL_CODE', ord($row->text('email_label_separator')))
            . $this->constant('OPTION_FIRST', array_fill_keys($options->strings('quote_if_first'), true))
            . $this->constant('OPTION_CONTAINS', $options->ascii('quote_if_contains'));
    }

    private function ownership(WriterSyntaxRow $row): string
    {
        $edges = $row->child('code_run_edges');
        $chain = $row->child('closer_chain');
        if (!$edges->flag('end_requires_no_attributes') || $row->text('transparent_neighbor') !== 'braced_comment'
            || $row->text('run_owner') !== 'unescaped_first_unit_of_run' || $row->text('glued_target_on_tree') !== 'escape_prefix'
            || $chain->text('scope') !== 'direct_text_children' || !$chain->flag('skip_nested_owners')
            || !$chain->flag('skip_glued_empty_pair') || $chain->text('stop_at') !== 'same_mark_opener_in_failed_parse'
            || $row->text('line_target') !== 'first_character_or_ordered_delimiter'
            || $row->text('behind_marker') !== 'individual_escape_without_line_kind') {
            throw new UnexpectedValueException('Unsupported writer ownership rules');
        }
        $this->data('inline-braces')->named('order', $row->text('transparent_neighbor'));
        if ($row->strings('reference_restore') !== ['all_together', 'each_in_document_order_with_earlier_choices']) {
            throw new UnexpectedValueException('Unsupported reference restoration order');
        }
        $forms = array_map(fn (string $form): string => RefForm::from($form)->value, $row->strings('key_from_content'));
        $run = $this->data('../conformance/writer-escape-tables')->named('opener_kinds', 'hyphen_run');

        return $this->nodeSet('RUN_START', $edges, 'starts_with_run')
            . $this->nodeSet('RUN_END', $edges, 'ends_with_run')
            . "    /** @var array<string, true> */\n    public const TICK_NODES = self::RUN_START + self::RUN_END;\n\n"
            . $this->constant('COMMENT_FORM', CommentForm::Braced->value)
            . $this->constant('CONTENT_KEYS', $forms)
            . $this->constant('HYPHEN_OFFSET', $run->rows('predicates')[0]->integer('escape_offset'))
            . $this->constant('TREE_DASH_OFFSET', $row->integer('hyphen_offset_when_second_starts_tree_dash'));
    }

    /** Generate both representations only for sets used by the typed and compact tree walkers. */
    private function nodeSet(string $name, WriterSyntaxRow $row, string $field, bool $compact = true, string ...$others): string
    {
        $nodes = [];
        foreach ([$field, ...$others] as $source) {
            foreach ($row->strings($source) as $value) {
                $node = NodeType::from($value);
                $nodes[$node->value] = 'NodeType::' . $node->name;
            }
        }
        if (!$nodes) {
            throw new UnexpectedValueException("Empty node set $field");
        }
        $out = $compact ? $this->constant($name, array_fill_keys(array_keys($nodes), true)) : '';

        return $out . "    /** @var list<NodeType> */\n    public const {$name}_KINDS = [\n        "
            . implode(",\n        ", $nodes) . ",\n    ];\n\n";
    }

    private function delimiterMark(string $node): string
    {
        return $this->data('inline-delimiters')->named('delimiters', NodeType::from($node)->value, 'node')->text('mark');
    }

    private function braceProbes(WriterSyntaxRow $row, WriterSyntaxRow $rescue): string
    {
        $value = $rescue->child('apparent_value');
        if ($value->text('after') !== 'attribute_key' || $value->text('optional_blanks_around') !== 'key_value_separator'
            || $value->text('quote') !== 'output_quote' || $value->text('escape_if_before_closing_quote') !== 'opening_brace'
            || !$value->flag('keep_inner_escapes') || $rescue->child('depth')->text('from') !== 'bulk'
            || $rescue->child('depth')->text('escape') !== 'brackets_beyond_inline_cap') {
            throw new UnexpectedValueException('Unsupported quote or depth rescue');
        }
        if ($rescue->strings('attribute_brace_order') !== ['glued_before_node', 'last_inside_before_own_attributes', 'nearest_before_node']
            || $rescue->text('split_dash') !== 'first_text_hyphen_after_tree_dash'
            || $rescue->text('quote_before_run') !== 'bracket_else_second_unit') {
            throw new UnexpectedValueException('Unsupported brace, dash or quote rescue order');
        }
        $raw = $this->data('inline-braces')->named('order', $row->text('exclude_after_code'));
        $marks = fn (string $field): string => implode('', array_map($this->delimiterMark(...), $row->strings($field)));

        $keys = $this->data('attribute-block')->named('shapes', 'key')->child('shape')->ascii('first');
        $block = $this->data('attribute-block')->child('block');
        $repeat = $row->integer('empty_pair_run');
        $empty = [];
        $nonKeys = '';
        foreach ($this->data('inline-delimiters')->rows('delimiters') as $delimiter) {
            $mark = $delimiter->text('mark');
            if ($delimiter->text('form') !== 'braced') {
                continue;
            }
            $empty[$block->text('opener') . str_repeat($mark, $repeat) . $block->text('closer')] = true;
            if (!str_contains($keys, $mark)) {
                $nonKeys .= $mark;
            }
        }

        return $this->constant('NON_KEY_MARKS', $nonKeys)
            . $this->constant('AFTER_CODE', str_replace($raw->text('opener')[1], '', $nonKeys))
            . $this->constant('UNCLOSED_MARKS', $marks('unclosed_before_comment'))
            . $this->constant('EMPTY_PAIR_RUN', $repeat)
            . $this->constant('EMPTY_PAIRS', $empty)
            . $this->constant('EMPTY_PAIR_WIDTH', $repeat + 2)
            . $this->constant('RAW_SUFFIX', $raw->text('opener'))
            . $this->constant('PARTIAL_ATTRIBUTE', $this->partialAttribute($row));
    }

    private function partialAttribute(WriterSyntaxRow $row): string
    {
        $attrs = $this->data('attribute-block');
        $key = $attrs->named('shapes', 'key')->child('shape');
        $sigils = $attrs->named('parts', 'class')->text('sigil') . $attrs->named('parts', 'id')->text('sigil');
        $exclude = '';
        foreach ($row->strings('class_or_id_next_excludes') as $token) {
            $exclude .= match ($token) {
                'whitespace' => '\s',
                'opening_brace' => preg_quote($attrs->child('block')->text('opener'), '/'),
                'closing_brace' => preg_quote($attrs->child('block')->text('closer'), '/'),
                default => throw new UnexpectedValueException("Unsupported class or id exclusion $token"),
            };
        }
        $rest = $key->ascii('rest') . $row->ascii('key_rest_extra');

        return '/^(?:[' . preg_quote($sigils, '/') . '][^' . $exclude . ']|[' . preg_quote($key->ascii('first'), '/')
            . '][' . preg_quote($rest, '/') . ']*' . preg_quote($attrs->named('parts', 'key_value')->text('separator'), '/') . ')/';
    }

    private function bracketProbes(WriterSyntaxRow $row): string
    {
        $brackets = $this->data('inline-brackets');
        $atoms = $this->data('inline-atoms');
        $sigils = $this->data('inline-sigils');
        $openers = function (string $field) use ($row, $brackets, $atoms, $sigils): string {
            $out = '';
            foreach ($row->strings($field) as $name) {
                $out .= match ($name) {
                    'inline_extension' => $sigils->named('sigils', $name)->text('sigil'),
                    'inline_footnote', 'plain_pair' => $brackets->named('brackets', $name)->text('opener')[0],
                    'code_span' => $atoms->named('atoms', $name)->text('opener_run'),
                    'math_inline' => $atoms->named('atoms', $name)->text('prefix'),
                    default => $atoms->named('atoms', $name)->text('opener')[0],
                };
            }

            return $out;
        };
        if ($row->text('alt_adjacent_pair') !== 'close_then_open') {
            throw new UnexpectedValueException('Unsupported alt bracket pair');
        }

        return $this->constant('CROSSING_OPENERS', $openers('crossing_openers'))
            . $this->constant('ALT_OPENERS', $openers('alt_with_bracket'))
            . $this->nodeSet('CHAIN_OPENERS', $row, 'chain_openers')
            . $this->nodeSet('NESTED_BARRIERS', $row, 'nested_barriers')
            . $this->nodeSet('BRACKETED', $row, 'chain_openers', false, 'nested_barriers')
            . "    /** @var array<string, true> */\n    public const BRACKETED = self::CHAIN_OPENERS + self::NESTED_BARRIERS;\n\n";
    }

    private function edgeProbes(WriterSyntaxRow $row): string
    {
        $pair = $row->child('pair_substitute');
        if ($row->text('keep_lengthening_tick_if') !== 'reported_tick_opener'
            || $row->text('drop_lengthening_escape_if') !== 'reported_inside_owner'
            || $row->text('delete_requires') !== 'only_braced_openers_inside') {
            throw new UnexpectedValueException('Unsupported edge repair filter');
        }

        return $this->constant('QUOTE_RETRY', array_fill_keys($row->strings('quote_retry_neighbors'), true))
            . $this->constant('BRACED_DASH_OFFSET', $row->integer('braced_dash_offset'))
            . $this->character('DEFER_AFTER_NAME', $row->text('defer_in_group_after_name'))
            . $this->constant('PAIR_EDGE', $pair->text('edge'))
            . $this->constant('PAIR_STAND_IN', $pair->text('stand_in'))
            . $this->constant('REUSE_TICKS', $this->delimiterMark($row->text('reuse_authored_ticks')));
    }

    private function lineProbes(WriterSyntaxRow $row): string
    {
        $lines = $this->data('line-shapes');
        $partial = $row->child('partial_fence');
        if ($partial->integer('repeat') !== 2) {
            throw new UnexpectedValueException('The short fence probe looks ahead one unit');
        }
        $fences = [];
        foreach ($partial->strings('rows') as $name) {
            $mark = $this->part($lines, $name)->ascii('chars');
            $fences[ord($mark)] = true;
        }
        if (!$row->flag('also_if_captioned') || !$row->flag('unfenced_quote_takes_comment')
            || $row->text('open_container_check') !== 'last_child') {
            throw new UnexpectedValueException('Unsupported comment attachment probe');
        }

        return $this->constant('SHORT_FENCES', $fences)
            . $this->constant('ORDERED_PREFIX', $row->ascii('ordered_prefix'))
            . $this->constant('METADATA_EXTRA', array_fill_keys($row->strings('metadata_extra'), true))
            . $this->nodeSet('OPEN_CONTAINER', $row, 'open_unfenced', false)
            . $this->nodeSet('COMMENT_BELOW', $row, 'comment_below', false);
    }

    private function lintPositions(WriterSyntaxRow $row): string
    {
        $scan = $row->child('caption_scan');
        $model = $this->data('lint-model');
        $catalog = $this->data('lint-rules');
        $catalog->named('rules', $row->text('caption_rule'), 'id');
        if (!$scan->flag('inside_caption_skip_initial_paragraph_mark') || $scan->flag('inside_caption_hard_break_counts_as_content')) {
            throw new UnexpectedValueException('Unsupported caption scan');
        }
        $header = $this->data('table-marks')->child('header_cell_mark')->text('mark');
        $pairs = [];
        $plain = [];
        $table = [];
        foreach ($row->strings('pair_rules') as $id) {
            $catalog->named('rules', $id, 'id');
            $mark = $model->named('rules', $id, 'id')->child('each')->pairMark();
            $pairs[$id] = $mark;
            $pattern = preg_quote($mark, '/');
            $plain[] = $pattern;
            // A header marker counts only behind an escape. Other pair probes are identical.
            $table[] = $mark === substr($header, 1)
                ? '(?<!' . preg_quote($header[0], '/') . ')' . $pattern . '|' . preg_quote('\\' . $header, '/')
                : $pattern;
        }
        $single = array_filter($pairs, fn (string $mark): bool => strlen($mark) === 1);
        $starts = array_map(fn (string $mark): string => $mark[0], $pairs);

        return $this->constant('PAIR_RULES', $pairs)
            . $this->constant('PAIR_PATTERN', '/' . implode('|', $plain) . '/')
            . $this->constant('TABLE_PAIR_PATTERN', '/' . implode('|', $table) . '/')
            . $this->constant('SINGLE_PAIRS', implode('', $single))
            . $this->constant('PAIR_STARTS', implode('', array_unique($starts)))
            . $this->nodeSet('CAPTION_FIRST', $scan, 'first_line', false)
            . $this->nodeSet('CAPTION_LATER', $scan, 'continuation_only', false);
    }

    private function certificates(WriterSyntaxRow $row): string
    {
        $reject = $row->text('plain_text_reject');
        $tight = $row->ascii('ascii_alphanumeric_neighbors');
        $spaced = $row->ascii('ascii_alphanumeric_neighbors_with_optional_space');
        $words = [];
        foreach (str_split($spaced) as $mark) {
            $words[$mark] = '/[A-Za-z0-9] ?' . preg_quote($mark, '/') . ' ?[A-Za-z0-9]/';
        }
        $class = '[' . preg_quote($tight, '/') . ']';
        $legacy = $row->child('legacy_slash');
        $forest = $row->child('bracket_forest');
        $this->validateForest($forest);
        if ($row->text('quote_escapes_only') !== 'output_quote' || $legacy->text('first') !== 'ascii_letter') {
            throw new UnexpectedValueException('Unsupported writer certificate');
        }
        $slash = preg_quote($this->delimiterMark(NodeType::Emphasis->value), '~');
        $pattern = '~(?<!' . preg_quote($legacy->text('not_after'), '~') . ')' . $slash
            . '[A-Za-z][^' . preg_quote($legacy->ascii('rest_exclude'), '~') . ']{0,' . $legacy->integer('rest_max') . '}' . $slash . '~';

        return $this->constant('PLAIN_PROBE', $reject . $tight . $spaced)
            . $this->constant('PLAIN_REJECT', '/[' . preg_quote($reject, '/') . ']/u')
            . $this->constant('PLAIN_NEIGHBORS', '/(?<![A-Za-z0-9])' . $class . '|' . $class . '(?![A-Za-z0-9])/u')
            . $this->constant('SPACED_WORDS', $words)
            . $this->constant('LEGACY_TRIGGERS', $row->text('legacy_pair_triggers'))
            . $this->constant('LEGACY_SLASH', $pattern)
            . $this->constant('FOREST_EXCLUDED', array_fill_keys($forest->strings('excluded_keys'), true))
            . $this->constant('FOREST_LEAF', $this->data('inline-brackets')->named('brackets', 'plain_pair')->text('opener') . ' ');
    }

    /**
     * The shared certificate is a subset of PHP's pre-repair pass, which also
     * admits other valid lowercase keys and values before full verification.
     * Check the supported subset here without narrowing that existing pass.
     */
    private function validateForest(WriterSyntaxRow $forest): void
    {
        if ($forest->text('root') !== 'single_paragraph' || $forest->strings('owners') !== [NodeType::Span->value]
            || $forest->text('leaf') !== 'opening_bracket_then_space'
            || $forest->text('attributes') !== 'nonempty_key_values_with_unique_valid_keys'
            || $forest->strings('key_chars') !== ['-', '0-9', 'a-z']
            || $forest->strings('value_chars') !== ["\n", ' ', '0-9', 'A-Z', 'a-z']) {
            throw new UnexpectedValueException('Unsupported bracket forest certificate');
        }
    }

    private function recovery(WriterSyntaxRow $row): string
    {
        $authored = $row->child('authored');
        $reference = $row->child('reference');
        if ($authored->strings('requires') !== ['source', 'byte_range']
            || $authored->strings('order') !== ['failed_leaves', 'remaining_changed_leaves']
            || $authored->text('verify') !== 'whole_output'
            || $reference->strings('requires') !== ['key', 'rawRef']
            || $reference->strings('match') !== ['content', 'key', 'refForm']) {
            throw new UnexpectedValueException('Unsupported authored leaf or reference recovery');
        }
        $wraps = $row->child('table_fragments');
        if ($wraps->text('count') !== 'one_wrap_per_nonempty_continuation_fragment'
            || $wraps->text('line') !== 'one_through_continuation_lines'
            || $wraps->text('column') !== 'zero_through_colspan_minus_one'
            || $wraps->strings('content_order') !== ['row', 'col', 'line'] || $wraps->text('without_fact') !== 'one_line') {
            throw new UnexpectedValueException('Unsupported table wrap projection');
        }
        $quotes = $row->child('quote_prefix');
        $mark = $this->part($this->data('line-shapes'), 'quote')->text('text');
        $title = $row->child('extension');
        if ($quotes->text('max') !== 'authored_quote_depth' || $title->text('div_title') !== 'single_line_read_whole_between_quotes'
            || $title->text('block_source') !== 'claimable_name' || $title->text('fence_title') !== 'quoted_text'
            || $title->text('core_readback') !== 'canonical_content') {
            throw new UnexpectedValueException('Unsupported source recovery');
        }
        $suffix = '[' . preg_quote($title->ascii('plain_title_word_suffix'), '/') . ']?';
        $word = '[\p{L}\p{N}]+' . $suffix;

        return $this->constant('QUOTE_PREFIX', preg_quote($mark, '/') . '[ \t]{0,' . $quotes->integer('optional_blanks_after_each') . '}')
            . $this->constant('PLAIN_TITLE', '/^' . $word . '(?: ' . $word . ')*$/Du');
    }
}
