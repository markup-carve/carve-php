<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\RenderLog;
use MarkupCarve\Carve\Writer\Writer;

/**
 * C2-H-216: under `roundtrip` each run of snippet definitions among the document's blocks is one
 * `<template data-carve-snippets>`, the run as the canonical writer spells it. A run with a definition of an included
 * file carries the scope.
 *
 * @internal
 */
final class TypedSnippetTemplates
{
    /**
     * @var list<\MarkupCarve\Carve\Ast\Node\SnippetDefinition>
     */
    private array $run = [];

    private bool $included = false;

    /**
     * @param array<int, true> $own The definitions among the document's own blocks, by object id.
     * @param \MarkupCarve\Carve\Html\Typed\TypedHtmlRenderer $r
     * @param \MarkupCarve\Carve\Html\RenderLog $log
     */
    public function __construct(private readonly array $own, private readonly TypedHtmlRenderer $r, private readonly RenderLog $log)
    {
    }

    /**
     * Takes a block of the document at its place: a definition joins the run and first ends a run of abbreviation
     * definitions; any other block ends the run.
     *
     * @param \MarkupCarve\Carve\Ast\BlockContent $child
     * @param int $depth
     * @param array<string> $out
     * @param \MarkupCarve\Carve\Html\Typed\TypedAbbreviationTemplates|null $abbreviations
     *
     * @return bool Whether the block is a definition, which writes nothing else.
     */
    public function take(BlockContent $child, int $depth, array &$out, ?TypedAbbreviationTemplates $abbreviations): bool
    {
        if (!$child instanceof SnippetDefinition) {
            $this->flush($depth, $out);

            return false;
        }
        $abbreviations?->flush($depth, $out);
        $this->run[] = $child;
        $this->included = $this->included || !isset($this->own[spl_object_id($child)]);

        return true;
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
        $run = $this->run;
        $scope = $this->included ? ' data-carve-snippet-scope="include"' : '';
        $this->run = [];
        $this->included = false;
        $written = Writer::writeWithDiagnostics(new Document(array_map($this->plain(...), $run), astVersion: AstVersion::CURRENT));
        foreach ($written->diagnostics as $entry) {
            // A field the template cannot carry degrades the authored definition as a construct in the render.
            $language = $entry->code->value === 'field-unspellable' && str_ends_with((string)$entry->path, '/lang');
            $this->log->loss(
                $language ? 'structure-unspellable' : $entry->code->value,
                'warning',
                [],
                $run[0]->pos?->file,
                at: $run[0],
            );
            $this->log->lastMessage($language ? 'Carve source cannot spell a text node here' : $entry->message);
        }
        $source = str_ends_with($written->source, "\n") ? substr($written->source, 0, -1) : $written->source;
        $out[] = $this->r->pad($depth) . '<template data-carve-snippets' . ($this->r->o->xhtml ? '=""' : '') . $scope . '>'
            . Escape::carrierText($source) . '</template>';
    }

    /**
     * C2-I-098: an abbreviation in a definition, at any depth, is its term as text in the template, which holds no
     * abbreviation definition; the reader applies the document's abbreviations again.
     */
    private function plain(SnippetDefinition $def): SnippetDefinition
    {
        $plain = (new ChildListRewriter($this->plainList(...)))->rewrite($def);
        assert($plain instanceof SnippetDefinition);

        return $plain;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function plainList(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node instanceof Abbreviation) {
                $node = new Text($node->key);
            }
            $last = $out === [] ? null : $out[count($out) - 1];
            if ($last instanceof Text && $node instanceof Text && $this->bare($last) && $this->bare($node)) {
                $out[count($out) - 1] = new Text($last->value . $node->value);

                continue;
            }
            $out[] = $node;
        }

        return $out;
    }

    private function bare(Text $text): bool
    {
        return $text->attrs === null && $text->data === null && $text->pos === null && $text->segments === null
            && $text->metadata === null && $text->dir === null && $text->lang === null;
    }
}
