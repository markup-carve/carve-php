<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Enum\XrefNamespace;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Diagnostics\ByteRange;

/**
 * The references of a document that a fix pass must keep: what each one resolves to, and which text is its label.
 *
 * @internal
 */
final class FixReferences
{
    /**
     * @var string
     */
    private const NESTED = 'nested link';

    /**
     * In source order; those of included files stand last.
     *
     * @var list<\MarkupCarve\Carve\Cli\FixUse>
     */
    public readonly array $uses;

    /**
     * The range of each definition label or heading that a use resolves to, by group.
     *
     * @var array<string, \MarkupCarve\Carve\Diagnostics\ByteRange>
     */
    private array $targets = [];

    /**
     * The ranges of all definition labels and headings.
     *
     * @var list<\MarkupCarve\Carve\Diagnostics\ByteRange>
     */
    private array $anchors = [];

    /**
     * The first definition of each group in each file.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private array $definitions = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node>
     */
    private array $headings = [];

    /**
     * The link around each node in it, by the object id of the node.
     *
     * @var array<int, \MarkupCarve\Carve\Cli\FixUse>
     */
    private array $linkAround = [];

    public function __construct(Document $document, private readonly string $source)
    {
        $nodes = array_filter((new NodeWalker($document))->all(), $this->isRead(...));
        $order = array_map($this->order(...), $nodes);
        array_multisort($order, SORT_NUMERIC, array_keys($nodes), SORT_NUMERIC, $nodes);
        foreach ($nodes as $node) {
            $this->readAnchor($node);
        }
        $uses = [];
        foreach ($nodes as $node) {
            $use = $this->use($node);
            if ($use === null) {
                continue;
            }
            $uses[] = $use;
            if ($node instanceof Link && $use->kind !== self::NESTED) {
                foreach ((new NodeWalker($node))->all() as $inside) {
                    $this->linkAround[spl_object_id($inside)] = $use;
                }
            }
        }
        $this->uses = $uses;
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Diagnostics\ByteRange>
     */
    public function targets(): array
    {
        return $this->targets;
    }

    /**
     * @return list<\MarkupCarve\Carve\Diagnostics\ByteRange>
     */
    public function anchors(): array
    {
        return $this->anchors;
    }

    private function isRead(Node $node): bool
    {
        return $node instanceof Heading || $this->definedGroup($node) !== null || $node instanceof Xref
            || $node instanceof Autolink || $this->labelGroup($node) !== null;
    }

    private function order(Node $node): int
    {
        return $this->region($node)->startOffset ?? PHP_INT_MAX;
    }

    private function region(Node $node): ?ByteRange
    {
        $pos = property_exists($node, 'pos') ? $node->pos : null;

        return $pos instanceof Position && $pos->file === null ? new ByteRange($pos->startOffset, $pos->endOffset) : null;
    }

    private function place(Node $node): string|int|null
    {
        $pos = property_exists($node, 'pos') ? $node->pos : null;
        if (!$pos instanceof Position) {
            return null;
        }

        return $pos->file === null ? $pos->startOffset : $pos->file . ':' . $pos->startOffset;
    }

    private function anchorRegion(Node $node): ?ByteRange
    {
        return $node instanceof Heading ? $this->region($node) : $this->definitionLabel($node);
    }

    private function readAnchor(Node $node): void
    {
        $range = $this->anchorRegion($node);
        if ($range !== null) {
            $this->anchors[] = $range;
        }
        if ($node instanceof Heading) {
            $id = $node->attrs->id ?? $node->generatedId;
            if ($id !== null) {
                $this->headings[$id] ??= $node;
            }

            return;
        }
        $group = $this->definedGroup($node);
        if ($group !== null) {
            $this->definitions[$this->inFile($this->file($node), $group)] ??= $node;
        }
    }

    private function file(Node $node): ?string
    {
        $pos = property_exists($node, 'pos') ? $node->pos : null;

        return $pos instanceof Position ? $pos->file : null;
    }

    private function inFile(?string $file, string $group): string
    {
        return ($file ?? '') . "\n" . $group;
    }

    /**
     * C2-N-054: a definition is looked up in the file of the use, then outward. One in a file between it and the source is
     * left out, as no fix changes either.
     */
    private function definition(Node $node, string $group): ?Node
    {
        $own = $this->definitions[$this->inFile($this->file($node), $group)] ?? null;

        return $own ?? $this->definitions[$this->inFile(null, $group)] ?? null;
    }

    private function definedGroup(Node $node): ?string
    {
        return $node instanceof LinkReferenceDefinition || $node instanceof Footnote || $node instanceof AbbreviationDef
            ? $node->namespace . ':' . $node->key
            : null;
    }

    /**
     * A definition up to its content, which is no part of the label.
     */
    private function definitionLabel(Node $node): ?ByteRange
    {
        $whole = $this->definedGroup($node) === null ? null : $this->region($node);
        if ($whole === null) {
            return null;
        }
        $content = property_exists($node, 'children') && is_array($node->children) ? $node->children[0] ?? null : null;
        $end = $content instanceof Node ? $this->region($content)?->startOffset : null;

        return new ByteRange($whole->startOffset, $end ?? $whole->endOffset);
    }

    /**
     * The use a node is, if it resolves; it notes the definition or the heading as the target of its group.
     */
    private function use(Node $node): ?FixUse
    {
        $at = $this->place($node);
        if ($at === null) {
            return null;
        }
        $id = $this->namedId($node);
        $named = $id === null ? null : $this->headings[$id] ?? null;
        if ($named !== null) {
            return $this->resolved($node, 'id:' . $id, $at, null, $named);
        }
        $group = $this->labelGroup($node);
        $definition = $group === null ? null : $this->definition($node, $group);
        if ($group === null || ($node instanceof FootnoteRef && $definition === null)) {
            return null;
        }
        // A link with its destination behind it has no label, but a reference around it can end it.
        $labeled = !$node instanceof Autolink && (!$node instanceof Link || $node->refForm !== null);
        $region = $labeled ? $this->region($node) : null;
        $target = $definition ?? $this->headings[$this->fragment($this->destination($node)) ?? ''] ?? null;

        $label = $region === null ? null : $this->useLabel($node, $region);

        return $this->resolved($node, $group, $at, $label, $target);
    }

    private function resolved(Node $node, string $group, string|int $at, ?ByteRange $label, ?Node $target): FixUse
    {
        $range = $target === null ? null : $this->anchorRegion($target);
        if ($range !== null) {
            $this->targets[$group] ??= $range;
        }

        $place = $target === null ? null : $this->place($target);
        // A link, an autolink or a cross-reference inside a link is written as its text, so it is a kind of its own.
        $around = $node instanceof Link || $node instanceof Autolink || $node instanceof Xref
            ? $this->linkAround[spl_object_id($node)] ?? null
            : null;

        $kind = $around === null ? $node->type()->value : self::NESTED;

        return new FixUse($kind, $group, $at, $label, $this->region($node), $place, $around?->target);
    }

    /**
     * The heading id a cross-reference or a link without a label names.
     */
    private function namedId(Node $node): ?string
    {
        if ($node instanceof Xref) {
            return $node->namespace === XrefNamespace::Heading ? $node->key : null;
        }

        return $node instanceof Link && $node->refForm === null ? $this->fragment($node->href) : null;
    }

    /**
     * The group of a footnote reference, of an abbreviation, and of a link or image that resolves.
     */
    private function labelGroup(Node $node): ?string
    {
        if ($node instanceof Autolink) {
            return 'autolink:';
        }
        if (!$node instanceof FootnoteRef && !$node instanceof Abbreviation && !$node instanceof Link && !$node instanceof Image) {
            return null;
        }
        $needsTarget = $node instanceof Link || $node instanceof Image;

        return $needsTarget && $this->destination($node) === null ? null : $node->namespace . ':' . $node->key;
    }

    private function destination(Node $node): ?string
    {
        if ($node instanceof Link) {
            return $node->href;
        }

        return $node instanceof Image && $node->refForm !== null ? $node->src : null;
    }

    private function fragment(?string $href): ?string
    {
        if ($href === null || !str_starts_with($href, '#')) {
            return null;
        }
        $id = substr($href, 1);
        $decoded = rawurldecode($id);

        return preg_match('/%(?![0-9A-Fa-f]{2})/', $id) !== 1 && mb_check_encoding($decoded, 'UTF-8') ? $decoded : $id;
    }

    /**
     * The text of a full reference is no part of its label.
     */
    private function useLabel(Node $node, ByteRange $whole): ByteRange
    {
        if ((!$node instanceof Link && !$node instanceof Image) || $node->refForm !== RefForm::Full) {
            return $whole;
        }
        $at = strrpos(substr($this->source, $whole->startOffset, $whole->endOffset - $whole->startOffset), '][');

        return $at === false ? $whole : new ByteRange($whole->startOffset + $at + 1, $whole->endOffset);
    }
}
