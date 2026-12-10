<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * The escaping test of the writer (C2-W-088 to C2-W-091), a port of carve-js write-check.ts in its order: the written
 * blocks are parsed again and compared with the tree they were written from. Where the parse reads a construct that
 * the tree does not hold, the opener of that construct takes a backslash; where a construct of the tree did not form,
 * it takes its other spelling (C2-W-005). What neither repairs is a loss. Offsets are bytes of a text's value.
 *
 * @phpstan-type OpenerStarts array{
 *     paragraphs: array<int, true>,
 *     columns: array<int, array<int, true>>,
 *     containers: array<int, array{int, int}>,
 *     firstDiv: int,
 *     lineBlockLines: array<int, true>,
 * }
 *
 * @internal
 */
final class Compare
{
    use CompareRules1;
    use CompareRules2;
    use CompareRules3;
    use CompareRules4;
    use CompareRules5;
    use CompareRules6;
    use CompareRules7;
    use CompareStageB;
    use CompareResume;

    /**
     * @var string A leading word that keeps a lost node read alone inline (`readAlone`).
     */
    private const LEAD = 'a ';

    /**
     * @var int The characters of a task box.
     */
    private const BOX_LENGTH = 3;

    /**
     * C2-A-162: positions and the results of resolution are not compared.
     *
     * @var list<string>
     */
    private const NODE_SLOTS = ['children', 'caption'];

    /**
     * @var array<string, true>
     */
    private const IGNORED_DATA = ['carve.source' => true, 'carve.style' => true, 'carve.annotation' => true];

    /**
     * The characters that read on into markup that stands directly behind them.
     *
     * @var string
     */
    private const JOINING = '\\!^$`';

    /**
     * The closing mark of each node that has one, for the escape of that mark in its content (C2-W-093).
     *
     * @var array<string, string>
     */
    public const CLOSING_MARKS = [
        'emphasis' => '/',
        'strong' => '*',
        'underline' => '_',
        'strike' => '~',
        'highlight' => '=',
        'superscript' => '^',
        'subscript' => ',',
        'insert' => '+',
        'delete' => '-',
        'span' => ']',
        'link' => ']',
        'inline_footnote' => ']',
        'inline_extension' => ']',
    ];

    /**
     * The nodes whose content a `]` closes.
     *
     * @var array<string, true>
     */
    public const BRACKETED = ['link' => true, 'span' => true, 'inline_footnote' => true, 'inline_extension' => true];

    /**
     * @var array<string, true>
     */
    private const VERBATIM = ['code' => true, 'literal_inline' => true, 'math' => true, 'raw_inline' => true];

    /**
     * C2-W-040: the containers whose title is quoted, so its markup quotes take a backslash.
     *
     * @var array<string, true>
     */
    private const QUOTED_TITLES = ['div' => true, 'admonition' => true, 'directive' => true];

    /**
     * @var array<string, true>
     */
    private const BRACKET_CONSTRUCTS = [
        'footnote_ref' => true,
        'inline_footnote' => true,
        'link' => true,
        'span' => true,
        'image' => true,
        'inline_extension' => true,
    ];

    /**
     * The constructs a backtick run opens, alone or behind `!` or `$` (C2-I-014, C2-I-018).
     *
     * @var array<string, true>
     */
    private const SPAN_TYPES = ['code' => true, 'literal_inline' => true, 'math' => true];

    /**
     * @var array<string, true>
     */
    private const INLINE_PARENTS = [
        'paragraph' => true,
        'heading' => true,
        'definition_term' => true,
        'cell_paragraph' => true,
        'line' => true,
        'citation_definition' => true,
        'snippet_definition' => true,
        'emphasis' => true,
        'strong' => true,
        'underline' => true,
        'strike' => true,
        'highlight' => true,
        'superscript' => true,
        'subscript' => true,
        'insert' => true,
        'delete' => true,
        'span' => true,
        'link' => true,
        'inline_footnote' => true,
        'inline_extension' => true,
        'leaf_extension' => true,
        'small_caps' => true,
    ];

    public function __construct(private readonly Check $c)
    {
    }
}
