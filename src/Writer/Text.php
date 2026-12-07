<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;

/**
 * The escapes of a text node (C2-W-088 to C2-W-099), decided from the contexts of `data/escape-contexts.json` before the
 * text is written: each character that a context can make an opener at its position takes a backslash, from the
 * characters around it in the written output, and from nothing that a later parse finds.
 *
 * @phpstan-type WriteState array{
 *     array<string, array<int, true>>|null, array<string, array<int, true>>, array<string, array<int, true>>,
 *     array<string, true>|null, array<string, array<int, true>>, int, bool, bool, bool, bool, bool, bool, bool, bool, bool,
 *     array<string, array<int, true>>, bool
 * }
 *
 * @internal
 */
class Text
{
    use TextFormatRules1;
    use TextFormatRules2;
    use TextFormatRules3;
    use TextFormatRules4;
    use TextFormatRules5;

    protected readonly NodeRead $read;

    public function __construct()
    {
        $this->read = new NodeRead();
    }

    /**
     * The lines `blockRead()` keeps for one outer write.
     *
     * @var int
     */
    protected const BLOCK_READS = 512;

    /**
     * @var string
     */
    protected const PUNCT = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

    /**
     * The marks of braced openers and closers (C2-I-055).
     *
     * @var string
     */
    protected const MARKS = '/*_~=+-^,#%';

    /**
     * @var array<string, true>
     */
    protected const DEFINITIONS = ['link_reference_definition' => true, 'footnote' => true, 'abbreviation_def' => true];

    /**
     * Inline nodes whose spelling holds no bracket that an outer bracket pairs with: the reader takes an atom whole, and
     * a link is sealed only by its strings (carve#6656). Any other node holds no such bracket when no string in it holds `]`.
     *
     * @var array<string, true>
     */
    protected const SEALED = [
        'comment' => true,
        'code' => true,
        'raw_inline' => true,
        'math' => true,
        'autolink' => true,
        'xref' => true,
        'footnote_ref' => true,
    ];

    /**
     * C2-I-036: the inline nodes that take no attribute block glued behind them.
     *
     * @var array<string, true>
     */
    protected const NO_HOSTS = [
        'mention' => true,
        'snippet_use' => true,
        'tag' => true,
        'smart_punctuation' => true,
        'abbreviation' => true,
        'comment' => true,
    ];

    /**
     * C2-I-036: the inline nodes that take an attribute block glued behind them.
     *
     * @var array<string, true>
     */
    protected const HOSTS = [
        'span' => true,
        'link' => true,
        'image' => true,
        'autolink' => true,
        'code' => true,
        'literal_inline' => true,
        'math' => true,
        'footnote_ref' => true,
        'inline_footnote' => true,
        'symbol' => true,
        'inline_extension' => true,
        'critic_comment' => true,
        'emphasis' => true,
        'strong' => true,
        'delete' => true,
        'insert' => true,
        'highlight' => true,
        'superscript' => true,
        'subscript' => true,
    ];

    /**
     * The inline nodes whose spelling holds no delimiter that pairs with text around them.
     *
     * @var array<string, true>
     */
    protected const WHOLE = [
        'code' => true,
        'raw_inline' => true,
        'math' => true,
        'literal_inline' => true,
        'comment' => true,
        'symbol' => true,
        'tag' => true,
        'mention' => true,
        'snippet_use' => true,
        'non_breaking_space' => true,
        'smart_punctuation' => true,
        'footnote_ref' => true,
        'autolink' => true,
    ];

    /**
     * C2-W-092: the punctuation a block opener of a first paragraph line starts with.
     *
     * @var string
     */
    protected const LINE_OPENERS = '#=>^|+:%-*.[{`~$!<';

    /**
     * The characters a smart punctuation run goes on with (C2-I-104 to C2-I-117).
     *
     * @var string
     */
    protected const RUN_CHARACTERS = '!+-.<=>()';

    /**
     * C2-I-092: the characters of a name and the dots that join its runs.
     *
     * @var string
     */
    protected const NAME = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-.';

    /**
     * Characters that take a backslash wherever they stand in text: a backtick run and the two quotes smart typography
     * replaces (C2-W-095).
     *
     * @var string
     */
    protected const ALWAYS = '`"\'';

    /**
     * The inline nodes written between backticks.
     *
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    protected const TICK_ATOMS = [NodeType::Code, NodeType::RawInline, NodeType::Math, NodeType::LiteralInline];

    /**
     * C2-W-088: the nodes whose content a leaf's backtick plan reads, written at the path of their `children`; a code
     * span reads over a bracket, so link and span text belong to the leaf around them.
     *
     * @var array<string, true>
     */
    protected const PLAN_SPANS = [
        'emphasis' => true,
        'strong' => true,
        'underline' => true,
        'strike' => true,
        'highlight' => true,
        'superscript' => true,
        'subscript' => true,
        'insert' => true,
        'delete' => true,
        'link' => true,
        'span' => true,
    ];

    /**
     * The characters that start a symbol name or an inline extension name.
     */
    protected const NAME_STARTS = Tables::SIGIL_SYMBOL_FIRST . Tables::SIGIL_INLINE_EXTENSION_FIRST;

    /**
     * C2-W-146: the pair rules of lint, each with its mark.
     *
     * @var array<array{0: string, 1: string}>
     */
    protected const PAIR_RULES = [
        ['_', 'deprecated-bare-underline'], ['~', 'deprecated-bare-strike'], ['=', 'deprecated-bare-highlight'],
        ['~~', 'markdown-strikethrough-double-tilde'], ['**', 'markdown-strong-double-star'],
    ];

    /**
     * @var string
     */
    public const DECIDED = '!"#$%\'(*+-./:<=>@[\\]^`{|}';
}
