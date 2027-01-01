<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\UrlPolicy as UrlPolicyOption;
use MarkupCarve\Carve\Resolve\Facts;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Resolve\WalkView;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use WeakMap;

/**
 * Renders a resolved tree to an HTML fragment (C2-H). Block elements and their layout live here,
 * inline content in InlineRenderer, tables in TableRenderer, the footnote section in NoteRenderer.
 *
 * @internal
 */
final class HtmlRenderer
{
    use DocumentHtml;
    use BlockHtml;
    use ImageParagraphHtml;
    use HeadingAndCodeHtml;
    use ListHtml;
    use ContainerHtml;

    /**
     * The writer of each block type, called with the node and the depth.
     *
     * @var array<string, string>
     */
    private const BLOCKS = [
        'paragraph' => 'paragraphBlock',
        'heading' => 'headingBlock',
        'thematic_break' => 'thematicBreak',
        'code_block' => 'codeBlockAt',
        'raw_block' => 'rawBlock',
        'block_quote' => 'quote',
        'list' => 'list',
        'definition_list' => 'descriptionList',
        'div' => 'div',
        'admonition' => 'admonition',
        'directive' => 'directive',
        'line_block' => 'lineBlock',
        'figure_group' => 'figureGroup',
        'table' => 'tableBlock',
        'include' => 'includeBlock',
        'section' => 'sectionBlock',
        'block_extension' => 'blockExtension',
        'leaf_extension' => 'leafExtension',
    ];

    /**
     * C2-H-211: the keys of the line options besides the class `line-numbers`.
     *
     * @var array<string>
     */
    /**
     * Blocks that never render at their place (C2-H-019, C2-H-070, C2-H-071).
     *
     * @var array<string, true>
     */
    private const SILENT = [
        'comment' => true,
        'frontmatter' => true,
        'link_reference_definition' => true,
        'footnote' => true,
        'abbreviation_def' => true,
        'citation_definition' => true,
        'snippet_definition' => true,
    ];

    public RenderLog $log;

    public RenderState $state;

    public AttrWriter $aw;

    public InlineRenderer $inline;

    public ?Profile $profile = null;

    private TableRenderer $tables;

    private NoteRenderer $notes;

    private ?TaskName $taskName = null;

    private HeadingPolicy $headingPolicy;

    /**
     * The encoder behind the readonly nodes extension renderers read; it reads each text's line starts once.
     */
    private ?TreeEncoder $extensionEncoder = null;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Node>|null The engine node of each node that an extension
     *   renderer got or handed back in this render.
     */
    private ?WeakMap $rendererNodes = null;

    private ?UrlPolicyOption $urlPolicy = null;

    private function __construct(private Node $doc, public Options $o, private ?string $source, ?Facts $facts)
    {
        $this->log = new RenderLog();
        foreach (SnippetExpander::losses($doc) as [$code, $node, $message]) {
            $this->log->loss($code, 'warning', [], $node->file, node: $node);
            $this->log->lastMessage($message);
        }
        if ($o->profile !== RenderProfile::Full) {
            $this->profile = new Profile($o->profile, $this->log, $o);
            $this->profile->measure($doc);
        }
        $this->state = new RenderState($doc, $o, $this->profile, $facts, $source);
        if ($this->profile !== null) {
            $this->profile->renderState = $this->state;
        }
        $this->aw = new AttrWriter($o, $this->log);
        $this->headingPolicy = new HeadingPolicy($o->headingShift, $o->roundtrip);
        $this->inline = new InlineRenderer($o, $this->state, $this->aw, $this->log, $this->renderExtension(...));
        $this->inline->profile = $this->profile;
        $this->tables = new TableRenderer($this);
        $this->notes = new NoteRenderer($this);
    }

    /**
     * @param \MarkupCarve\Carve\Node $doc A tree; it is resolved here unless `$resolved` is given.
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param string|null $source The source, needed only for `sourceLines`.
     * @param \MarkupCarve\Carve\Resolve\Facts|null $resolved Resolver::resolve(..., keep: true)->facts of this
     *   tree, unchanged since, which spares the renderer a walk; without it the output is the same.
     *
     * @return string
     */
    public static function render(Node $doc, Options $opts, ?string $source = null, ?Facts $resolved = null): string
    {
        return self::renderWithLog($doc, $opts, $source, $resolved)[0];
    }

    /**
     * @param \MarkupCarve\Carve\Node $doc
     * @param \MarkupCarve\Carve\EngineOptions $opts
     * @param string|null $source
     * @param \MarkupCarve\Carve\Resolve\Facts|null $resolved
     * @param bool $shifted The caller applied `headingShift` before its document transforms (C2-H-208).
     * @param \MarkupCarve\Carve\Node|null $shiftAbove The first heading the shift itself raised above 6.
     * @param bool $shiftFactKnown Whether the caller captured the shift fact before transforms.
     *
     * @return array{0: string, 1: \MarkupCarve\Carve\Html\RenderLog} C2-H-130: no output under `strictLosses` when a loss occurred.
     */
    public static function renderWithLog(
        Node $doc,
        Options $opts,
        ?string $source = null,
        ?Facts $resolved = null,
        bool $shifted = false,
        ?Node $shiftAbove = null,
        bool $shiftFactKnown = false,
    ): array {
        if (!$shifted && $opts->headingShift !== 0) {
            $doc = Extensions::copy($doc);
            HeadingShift::apply($doc, $opts->headingShift, $opts->rendered);
            // Facts are keyed by the nodes of the original tree; the copy is resolved again.
            $resolved = null;
        }
        $max = $opts->profile === RenderProfile::Full ? null : Profile::maxLength($opts->profile);
        if ($source !== null && $max !== null && strlen($source) > $max) {
            $log = new RenderLog();
            $log->error = 'the input is longer than the ' . $max . ' bytes the profile ' . $opts->profile->value . ' accepts';

            return ['', $log];
        }
        $gc = gc_enabled();
        // The tree holds no cycles; with the collector on, each walk fills its root buffer and starts full scans.
        gc_disable();
        $r = null;
        try {
            // C2-A-135: a tree resolved elsewhere is resolved again; no result field is read from it.
            if ($resolved === null) {
                SnippetExpander::expand($doc, $opts->roundtrip, $opts->semanticKeys);
                $resolved = Resolver::resolve($doc, $source, $opts, true)->facts;
            }
            $r = new self($doc, $opts, $source, $resolved);
            $html = $r->document();
            $above = $shiftFactKnown ? $shiftAbove : ($opts->headingShift !== 0
                ? HeadingShift::firstAboveSix($doc, new WalkView($opts->rendered)) : null);
            if ($above !== null) {
                $r->log->loss(HeadingShift::CODE, 'warning', ['shift' => $opts->headingShift], $above->file, node: $above);
                $r->log->lastMessage('The heading shift of ' . $opts->headingShift . ' raises a heading above level 6.');
            }
        } finally {
            if ($r !== null) {
                // The table and note writers and the inline writer's host callback point back at the renderer; left in
                // place, the cycle keeps the tree alive.
                unset($r->tables, $r->notes, $r->inline);
            }
            if ($gc) {
                gc_enable();
            }
        }
        $r->log->finish();
        if ($opts->allowLosses !== []) {
            // C2-H-204: allowed losses count for neither strictLosses nor maxLosses.
            $r->log->entries = array_values(array_filter(
                $r->log->entries,
                static fn (array $entry): bool => !isset($opts->allowLosses[$entry['code']]),
            ));
        }
        if ($opts->strictLosses && $r->log->entries !== []) {
            $html = '';
        }

        return [$html, $r->log];
    }

    /**
     * Indentation for internal callers outside a render. This pure form has no cross-call cache.
     */
    public static function pad(int $depth): string
    {
        return str_repeat('  ', $depth);
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return int|null
     */
    public function line(Node $node): ?int
    {
        return $this->state->sourceLines?->line($node);
    }
}
