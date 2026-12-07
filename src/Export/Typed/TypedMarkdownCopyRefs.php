<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Html\Typed\TypedXrefs;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;

/**
 * The resolve of a snippet copy (C2-N-092): the engine resolves the expanded tree again, so a reference, a
 * cross-reference and an abbreviation in a copy take the definitions of the document, and a number is given again.
 *
 * @internal
 */
final class TypedMarkdownCopyRefs
{
    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition>
     */
    private array $links = [];

    /**
     * The id of the first heading of each plain text (C2-I-083), read at the first reference that needs it.
     *
     * @var array<string, string>|null
     */
    private ?array $headings = null;

    private ?TypedXrefs $xrefs = null;

    /**
     * The document the cross-reference targets are read from: the caller's without its snippets (TypedMarkdownSnippets::targets()).
     */
    public ?TypedMarkdownTargets $targets = null;

    public function __construct(private Document $doc, private Options $o)
    {
        foreach ($doc->children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $this->links[$child->key] ??= $child;
            }
        }
    }

    public function resolved(InlineContent $node): InlineContent
    {
        return match (true) {
            $node instanceof Link => $node->key === null || $node->namespace !== 'link' ? $node : $this->link($node, $node->key),
            $node instanceof Image => $node->key === null || $node->namespace !== 'link' ? $node : $this->image($node, $node->key),
            $node instanceof Xref => $node->withHref($this->xrefTarget($node->key)),
            // The export takes the expansion of the first definition of the key.
            $node instanceof Abbreviation => $node->withExpansion(null),
            default => $node,
        };
    }

    /**
     * C2-I-081 to C2-I-084: the definition of the key, then the heading of its text.
     */
    private function link(Link $node, string $key): Link
    {
        $definition = $this->links[$key] ?? null;
        if ($definition !== null) {
            return $node->withHref($definition->href)->withTooltip($definition->tooltip);
        }
        $target = $node->refForm === 'shortcut' ? null : $this->headingId($key);

        return $node->withHref($target === null ? null : '#' . $target)->withTooltip(null);
    }

    private function image(Image $node, string $key): Image
    {
        $definition = $this->links[$key] ?? null;

        return $node->withSrc($definition?->href)->withTooltip($definition?->tooltip);
    }

    private function headingId(string $key): ?string
    {
        if ($this->headings === null) {
            $this->headings = [];
            $plain = new TypedPlainText(false, null);
            foreach ((new NodeWalker($this->doc))->filter(Heading::class) as $heading) {
                $id = $heading instanceof Heading ? $heading->attrs->id ?? $heading->generatedId : null;
                if ($id === null) {
                    continue;
                }
                $text = Resolver::nfc(Chars::fold($plain->of($heading->children)));
                if ($text !== '') {
                    $this->headings[$text] ??= $id;
                }
            }
        }
        if ($this->headings === []) {
            return null;
        }
        $text = Resolver::nfc(Chars::fold(PlainText::of(InlineRunner::parse($key, [0, strlen($key)], new InlineContext()))));

        return $text === '' ? null : $this->headings[$text] ?? null;
    }

    private function xrefTarget(string $key): ?string
    {
        if ($this->xrefs === null) {
            $written = new TypedPlainText(!$this->o->smartTypography, $this->o->textQuotes());
            $this->xrefs = new TypedXrefs($this->targets?->document() ?? $this->doc, $this->o, $written);
        }

        return $this->xrefs->plain($key) === null ? null : '#' . $key;
    }
}
