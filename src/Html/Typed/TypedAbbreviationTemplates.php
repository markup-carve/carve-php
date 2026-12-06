<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Html\AbbreviationSource;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\RenderLog;

/**
 * C2-H-178 to C2-H-181: under `roundtrip` each maximal run of the document's own abbreviation definitions is one
 * template carrying their canonical source. A definition of an included file ends a run and writes nothing.
 *
 * @internal
 */
final class TypedAbbreviationTemplates
{
    /**
     * The definitions of the document's own source, by object id.
     *
     * @var array<int, true>
     */
    private array $own = [];

    /**
     * @var array<\MarkupCarve\Carve\Ast\Generated\AbbreviationDef>
     */
    private array $run = [];

    public function __construct(
        Document $doc,
        private readonly TypedHtmlRenderer $r,
        private readonly TypedInlineRenderer $inline,
        private readonly RenderLog $log,
    ) {
        foreach ($doc->children as $child) {
            if ($child instanceof AbbreviationDef) {
                $this->own[spl_object_id($child)] = true;
            }
        }
    }

    /**
     * Takes a block of the document at its place: a definition joins the run, any other block first ends it.
     *
     * @param \MarkupCarve\Carve\Ast\BlockContent $child
     * @param int $depth
     * @param array<string> $out
     *
     * @return bool Whether the block is a definition, which writes nothing else.
     */
    public function take(BlockContent $child, int $depth, array &$out): bool
    {
        if ($child instanceof AbbreviationDef && isset($this->own[spl_object_id($child)])) {
            $this->run[] = $child;

            return true;
        }
        $this->flush($depth, $out);

        return $child instanceof AbbreviationDef;
    }

    /**
     * Ends the current run with its template.
     *
     * @param int $depth
     * @param array<string> $out
     */
    public function flush(int $depth, array &$out): void
    {
        if ($this->run === []) {
            return;
        }
        $source = [];
        foreach ($this->run as $def) {
            $attrs = $this->inline->attrsOf($def->attrs);
            $source[] = AbbreviationSource::definition($def->key, $def->expansion, $attrs, $def->lang, $this->log);
        }
        $this->run = [];
        $out[] = $this->r->pad($depth) . '<template data-carve-abbreviations' . ($this->r->o->xhtml ? '=""' : '') . '>'
            . Escape::carrierText(implode("\n\n", $source)) . '</template>';
    }
}
