<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use Generator;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Html\Typed\Diff\DiffLayout;
use MarkupCarve\Carve\Include\Expander;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use MarkupCarve\Carve\Snippet\IncludedDefinitions;
use MarkupCarve\Carve\Writer\StrayCode;
use MarkupCarve\Carve\Writer\Writer;
use MarkupCarve\Carve\Writer\WriteResult;

/**
 * HTML rendering methods for the mutable tree.
 *
 * @internal
 */
trait DocumentHtml
{
    /**
     * C2-H-001, C2-H-026, C2-H-093.
     *
     * @return string
     */
    private function document(): string
    {
        if ($this->o->roundtrip) {
            $this->roundtripIncludes();
        }
        $assembly = new DocumentAssembly();
        $sections = $this->o->sections;
        foreach ($this->flow() as $child) {
            if ($this->templateRun($child, $assembly, $assembly->depth())) {
                continue;
            }
            if ($sections && $child->type === 'heading' && ($this->profile === null || $this->profile->allowsBlock($child, 0))) {
                $this->openHeadingSection($child, $assembly);

                continue;
            }
            $depth = $assembly->depth();
            if ($child === $this->state->placingDirective) {
                $this->placeNotes($child, $depth, $assembly);

                continue;
            }
            $html = $this->block($child, $depth);
            if ($html !== null) {
                $assembly->out[] = $html;
            }
        }
        if ($assembly->abbreviations !== []) {
            $this->appendAbbreviations($assembly, $assembly->abbreviations, $assembly->depth());
        }
        if ($assembly->snippets !== []) {
            $assembly->out[] = $this->snippetTemplate($assembly->snippets, $assembly->depth());
        }
        while ($assembly->open !== []) {
            array_pop($assembly->open);
            $assembly->out[] = $this->state->pad($assembly->depth()) . '</section>';
        }
        if (!$this->state->notesPlaced) {
            $section = $this->notesSection(0, null);
            if ($section !== null) {
                $assembly->out[] = $section;
            }
        }
        $this->log->releaseAll();

        return implode("\n", $assembly->out);
    }

    /**
     * @param \MarkupCarve\Carve\Node $child
     * @param \MarkupCarve\Carve\Html\DocumentAssembly $assembly
     * @param int $depth
     */
    private function collectAbbreviation(Node $child, DocumentAssembly $assembly, int $depth): void
    {
        if ($child->file !== null) {
            if ($assembly->abbreviations !== []) {
                $this->appendAbbreviations($assembly, $assembly->abbreviations, $depth);
                $assembly->abbreviations = [];
            }

            return;
        }
        $assembly->abbreviations[] = $child;
    }

    /**
     * @param \MarkupCarve\Carve\Node $child
     * @param int $depth
     * @param \MarkupCarve\Carve\Html\DocumentAssembly $assembly
     */
    private function placeNotes(Node $child, int $depth, DocumentAssembly $assembly): void
    {
        foreach ($this->blocks($child->children ?? [], $depth) as $b) {
            $assembly->out[] = $b;
        }
        $section = $this->notesSection($depth, $child);
        if ($section !== null) {
            $assembly->out[] = $section;
        }
        $this->state->notesPlaced = true;
    }

    private function notesSection(int $depth, ?Node $directive): ?string
    {
        $fragment = $this->o->fragmentTargets;
        if ($fragment?->isBlock === true) {
            return $directive === null ? null : $this->state->pad($depth) . DiffFragmentTargets::PLACE;
        }
        $section = $this->notes->section($depth, $directive);
        if ($fragment !== null && $section !== null) {
            $fragment->section = (new DiffLayout())->indent($section, -$depth);
        }

        return $section;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $nodes
     *
     * @return \Generator<\MarkupCarve\Carve\Node>
     */
    public function documentBlocks(array $nodes): Generator
    {
        foreach ($nodes as $node) {
            if (
                $node->type === 'include' && $node->children !== null
                && ($this->profile === null || $this->profile->allowsBlockType('include'))
            ) {
                yield from $this->documentBlocks($node->children);
            } else {
                yield $node;
            }
        }
    }

    /**
     * C2-H-187: a template is read only in the flow of the document, so the snippet definitions of an include in a
     * container follow the outermost block, where `flatten` writes them too (C2-T-047). C2-N-077: the blocks of an
     * include outside the profile are not written.
     *
     * @return \Generator<\MarkupCarve\Carve\Node>
     */
    private function flow(): Generator
    {
        $templates = $this->o->roundtrip && $this->o->fragmentTargets?->isBlock !== true
            && ($this->profile === null || $this->profile->allowsBlockType('include'));
        $included = new IncludedDefinitions();
        foreach ($this->documentBlocks($this->doc->children ?? []) as $child) {
            yield $child;

            if ($templates && $child->kind !== NodeType::SnippetDefinition) {
                yield from $included->below($child);
            }
        }
    }

    private function roundtripIncludes(): void
    {
        $stack = array_reverse($this->doc->children ?? []);
        while ($stack !== []) {
            $node = array_pop($stack);
            if ($node->type === 'include' && $node->children !== null) {
                if ($this->profile === null || $this->profile->allowsBlockType('include')) {
                    $this->log->loss(
                        'include-expanded-roundtrip',
                        'warning',
                        ['path' => Expander::shownPath($node)],
                        $node->file,
                        node: $node,
                    );
                }

                continue;
            }
            foreach (array_reverse($node->children ?: $node->fallbackNodes()) as $child) {
                $stack[] = $child;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $child
     * @param \MarkupCarve\Carve\Html\DocumentAssembly $assembly
     *
     * @return void
     */
    private function openHeadingSection(Node $child, DocumentAssembly $assembly): void
    {
        $level = $child->level() ?? 1;
        while ($assembly->open !== [] && end($assembly->open) >= $level) {
            array_pop($assembly->open);
            $assembly->out[] = $this->state->pad($assembly->depth()) . '</section>';
        }
        $assembly->out[] = $this->sectionOpen($child, $assembly->depth());
        $assembly->open[] = $level;
        $assembly->out[] = $this->heading($child, $assembly->depth(), true);
    }

    /**
     * C2-H-178, C2-H-216 and C2-H-226. Flush runs before writing a different kind of template.
     * Returns true when the template handler consumes the block.
     *
     * @param \MarkupCarve\Carve\Node $child
     * @param \MarkupCarve\Carve\Html\DocumentAssembly $assembly
     * @param int $depth
     *
     * @return bool
     */
    private function templateRun(Node $child, DocumentAssembly $assembly, int $depth): bool
    {
        if (!$this->o->roundtrip || $this->o->fragmentTargets?->isBlock === true) {
            return $child->type === NodeType::AbbreviationDef->value;
        }
        if ($child->type === 'snippet_definition') {
            if ($assembly->abbreviations !== []) {
                $this->appendAbbreviations($assembly, $assembly->abbreviations, $depth);
                $assembly->abbreviations = [];
            }
            $assembly->snippets[] = $child;

            return true;
        }
        if ($assembly->snippets !== []) {
            $assembly->out[] = $this->snippetTemplate($assembly->snippets, $depth);
            $assembly->snippets = [];
        }
        if ($child->type === 'abbreviation_def') {
            $this->collectAbbreviation($child, $assembly, $depth);

            return true;
        }
        if ($assembly->abbreviations !== []) {
            $this->appendAbbreviations($assembly, $assembly->abbreviations, $depth);
            $assembly->abbreviations = [];
        }
        if ($child->type === NodeType::Frontmatter->value && $child->file === null) {
            $template = new FrontmatterTemplate($this->log, $this->o->xhtml);
            $first = $child === ($this->doc->children[0] ?? null) && $this->o->fragmentTargets?->startsTree !== false;
            $assembly->out[] = $this->state->pad($depth) . $template->render($child, $first);

            return true;
        }

        return false;
    }

    /**
     * C2-H-216: the template of a run of snippet definitions, the run as the canonical writer spells it. A run with a
     * definition of an included file carries the scope.
     *
     * @param array<\MarkupCarve\Carve\Node> $run
     * @param int $depth
     *
     * @return string
     */
    private function snippetTemplate(array $run, int $depth): string
    {
        $children = [];
        $scope = '';
        foreach ($run as $node) {
            $copy = Extensions::copy($node);
            $copy->children = self::plainAbbreviations($copy->children ?? []);
            $children[] = $copy;
            if ($node->file !== null) {
                $scope = ' data-carve-snippet-scope="include"';
            }
        }
        $doc = new Node('document', $children);
        $doc->f['astVersion'] = AstVersion::CURRENT;
        $document = TypedTree::fromInternal($doc, null);
        $written = (new StrayCode())->without(
            $document,
            static fn (Document $tree): WriteResult => Writer::writeWithDiagnostics($tree),
        );
        foreach ($written->diagnostics as $entry) {
            $this->log->loss($entry->code, 'warning', [], $run[0]->file, node: $run[0]);
            $this->log->lastMessage($entry->message);
        }
        $source = str_ends_with($written->source, "\n") ? substr($written->source, 0, -1) : $written->source;
        $presence = $this->o->xhtml ? '=""' : '';

        return $this->state->pad($depth) . '<template data-carve-snippets' . $presence . $scope . '>' . Escape::carrierText($source)
            . '</template>';
    }

    /**
     * C2-I-098: an abbreviation in a definition is its term as text in the template, which holds no abbreviation
     * definition; the reader applies the document's abbreviations again.
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function plainAbbreviations(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node->type === 'abbreviation') {
                $key = PlainText::str($node->f['key'] ?? '');
                $node = Node::at('text', -1, -1);
                $node->f['value'] = $key;
            } else {
                SnippetExpander::eachList($node, static function (array &$list): void {
                    $list = self::plainAbbreviations($list);
                });
            }
            $last = $out === [] ? null : $out[count($out) - 1];
            if (
                $last !== null && $last->type === 'text' && $node->type === 'text' && array_keys($last->f) === ['value']
                && array_keys($node->f) === ['value']
            ) {
                $last->f['value'] = PlainText::str($last->f['value']) . PlainText::str($node->f['value']);

                continue;
            }
            $out[] = $node;
        }

        return $out;
    }

    /**
     * C2-H-178: a run ends at every other top-level node.
     *
     * @param \MarkupCarve\Carve\Html\DocumentAssembly $assembly
     * @param array<\MarkupCarve\Carve\Node> $run
     * @param int $depth
     *
     * @return void
     */
    private function appendAbbreviations(DocumentAssembly $assembly, array $run, int $depth): void
    {
        if ($this->o->roundtrip) {
            $assembly->out[] = $this->abbreviationTemplate($run, $depth);
        }
    }

    /**
     * C2-H-178 to C2-H-181: one carrier at the place of each maximal definition run.
     *
     * @param array<\MarkupCarve\Carve\Node> $run
     * @param int $depth
     *
     * @return string
     */
    private function abbreviationTemplate(array $run, int $depth): string
    {
        $source = [];
        foreach ($run as $node) {
            $key = $node->f['key'] ?? '';
            $expansion = $node->f['expansion'] ?? '';
            $lang = $node->f['lang'] ?? null;
            $source[] = AbbreviationSource::definition(
                is_string($key) ? $key : '',
                is_string($expansion) ? $expansion : '',
                $node->attrs(),
                is_string($lang) ? $lang : null,
                $this->log,
            );
        }
        $source = implode("\n\n", $source);

        $presence = $this->o->xhtml ? '=""' : '';

        return $this->state->pad($depth) . '<template data-carve-abbreviations' . $presence . '>'
            . Escape::carrierText($source) . '</template>';
    }

    /**
     * C2-H-027: the id of the heading goes on the section.
     *
     * @param \MarkupCarve\Carve\Node $heading
     * @param int $depth
     *
     * @return string
     */
    private function sectionOpen(Node $heading, int $depth): string
    {
        $structural = $this->idCarriers($heading);
        $id = $this->headingId($heading);

        // An authored empty id is written as `id=""` (C2-A-032); build() reads an explicit '' as no id.
        $attr = $this->aw->build($structural, $id === '' ? null : $id ?? '', null)
            . ($id === '' ? ' id="' . Escape::attr($this->o->idPrefix) . '"' : '');

        return $this->state->pad($depth) . '<section' . $attr . '>';
    }

    /**
     * @param \MarkupCarve\Carve\Node $heading
     *
     * @return array<array{0: string, 1: string|null}>
     */
    private function idCarriers(Node $heading): array
    {
        if (!$this->o->roundtrip) {
            return [];
        }
        $attrs = $heading->attrs();
        if ($attrs instanceof Attrs && $attrs->id !== null) {
            return [['data-carve-explicit-id', null]];
        }

        return is_string($heading->f['generatedId'] ?? null) ? [['data-carve-generated-id', null]] : [];
    }

    /**
     * @param \MarkupCarve\Carve\Node $heading
     *
     * @return string|null
     */
    private function headingId(Node $heading): ?string
    {
        return Resolver::idOf($heading);
    }

    /**
     * The id argument of a heading's own element: an authored empty id is left to the attrs, which write it (C2-A-032).
     *
     * @param \MarkupCarve\Carve\Node $heading
     *
     * @return string|null
     */
    private function headingElementId(Node $heading): ?string
    {
        $id = $this->headingId($heading);

        return $id === '' ? null : $id ?? '';
    }
}
