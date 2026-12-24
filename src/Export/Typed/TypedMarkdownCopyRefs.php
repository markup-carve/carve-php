<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Extension\View\CoreFallback;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Html\Typed\TypedXrefs;
use MarkupCarve\Carve\Inline\Chars;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Resolve\PlainText;
use MarkupCarve\Carve\Resolve\Resolver;
use MarkupCarve\Carve\Writer\ReadbackScope;

/**
 * The resolve of a snippet copy (C2-N-092): the engine resolves the expanded tree again, so a reference, a
 * cross-reference and an abbreviation in a copy take the definitions of the document, and a number is given again.
 *
 * @internal
 */
final class TypedMarkdownCopyRefs
{
    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition>
     */
    private array $links = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node\AbbreviationDef>
     */
    private array $abbreviations = [];

    /**
     * The expanded includes around the definition being copied, innermost first; its references resolve in them
     * before the document (Resolver::definition()).
     *
     * @var array<int, \MarkupCarve\Carve\Ast\Node\IncludeNode>
     */
    public array $includes = [];

    /**
     * The id of the first heading of each plain text (C2-I-083), read at the first reference that needs it.
     *
     * @var array<string, string>|null
     */
    private ?array $headings = null;

    private ?TypedXrefs $xrefs = null;

    /**
     * `scope()` of each file, by the object id of its include, 0 for the document.
     *
     * @var array<int, \MarkupCarve\Carve\Writer\ReadbackScope>
     */
    private array $scopes = [];

    /**
     * The document the cross-reference targets are read from: the caller's without its snippets (TypedMarkdownSnippets::targets()).
     */
    public ?TypedMarkdownTargets $targets = null;

    public function __construct(private Document $doc, private Options $o)
    {
        foreach ($doc->children as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $this->links[$child->key] ??= $child;
            } elseif ($child instanceof AbbreviationDef) {
                $this->abbreviations[$child->key] ??= $child;
            }
        }
    }

    /**
     * C2-X-022: the core content of the extension nodes a copy puts in a fallback, as this render writes them.
     */
    public function coreFallback(): CoreFallback
    {
        return new CoreFallback(array_column($this->o->semanticKeys, 0), $this->o->stripAuthoredStyle);
    }

    /**
     * The keys and terms that the source of a claim in the copy is read with (C2-N-054, C2-N-055).
     */
    public function scope(): ReadbackScope
    {
        $scope = $this->scopes[0] ??= $this->within($this->doc, new ReadbackScope([], [], false));
        foreach (array_reverse($this->includes) as $include) {
            $scope = $this->scopes[spl_object_id($include)] ??= $this->within($include, $scope);
        }

        return $scope;
    }

    /**
     * The definitions of `$file` over `$outer`, or `$outer` itself for a file without any.
     */
    private function within(Document|IncludeNode $file, ReadbackScope $outer): ReadbackScope
    {
        $linkKeys = [];
        $abbreviations = [];
        foreach ($file->children ?? [] as $child) {
            if ($child instanceof LinkReferenceDefinition) {
                $linkKeys[$child->key] = true;
            } elseif ($child instanceof AbbreviationDef) {
                $abbreviations[$child->key] ??= $child->expansion;
            }
        }

        return $linkKeys === [] && $abbreviations === []
            ? $outer : new ReadbackScope($linkKeys + $outer->linkKeys, $abbreviations + $outer->abbreviations, false);
    }

    /**
     * The first link definition of a key in the includes around the copy, then in the document.
     */
    private function linkDefinition(string $key): ?LinkReferenceDefinition
    {
        foreach ($this->includes as $include) {
            foreach ($include->children ?? [] as $child) {
                if ($child instanceof LinkReferenceDefinition && $child->key === $key) {
                    return $child;
                }
            }
        }

        return $this->links[$key] ?? null;
    }

    private function abbreviationDefinition(string $key): ?AbbreviationDef
    {
        foreach ($this->includes as $include) {
            foreach ($include->children ?? [] as $child) {
                if ($child instanceof AbbreviationDef && $child->key === $key) {
                    return $child;
                }
            }
        }

        return $this->abbreviations[$key] ?? null;
    }

    public function resolved(InlineContent $node): InlineContent
    {
        return match (true) {
            $node instanceof Link => $node->key === null || $node->namespace !== 'link' ? $node : $this->link($node, $node->key),
            $node instanceof Image => $node->key === null || $node->namespace !== 'link' ? $node : $this->image($node, $node->key),
            $node instanceof Xref => $node->withHref($this->xrefTarget($node->key)),
            $node instanceof Abbreviation => $node->withExpansion($this->abbreviationDefinition($node->key)?->expansion),
            default => $node,
        };
    }

    /**
     * C2-I-081 to C2-I-084: the definition of the key, then the heading of its text.
     */
    private function link(Link $node, string $key): Link
    {
        $definition = $this->linkDefinition($key);
        if ($definition !== null) {
            return $node->withHref($definition->href)->withTooltip($definition->tooltip);
        }
        $target = $node->refForm === RefForm::Shortcut ? null : $this->headingId($key);

        return $node->withHref($target === null ? null : '#' . $target)->withTooltip(null);
    }

    private function image(Image $node, string $key): Image
    {
        $definition = $this->linkDefinition($key);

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
