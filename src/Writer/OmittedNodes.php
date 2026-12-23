<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

/**
 * C2-W-117, C2-X-023: the nodes that no source holds wherever they stand: an extension without a source form, whose
 * fallback is written, and a node that is written as nothing. They leave the tree before the write, since one of them
 * keeps the read-back from being compared with the tree.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class OmittedNodes
{
    /**
     * @var array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null> The loss of each such node by path, null for an
     *   empty text beside another text, which is none.
     */
    private array $found = [];

    public function __construct(private readonly NodeRead $read)
    {
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Diagnostics\Diagnostic|null>
     */
    public function in(Document $tree): array
    {
        $this->found = [];
        $this->node($tree, '');

        return $this->found;
    }

    /**
     * An attribute block of such an extension stands behind its fallback, and the write reports the fields of its slots,
     * so one with either stays.
     */
    private function isWrittenAsFallback(Node $node): bool
    {
        return ($node instanceof InlineExtension ? !$this->read->spellsExtension($node)
            : $node instanceof BlockExtension && $node->source === null)
            && !$this->read->hasAny($node, UnhostedFields::TEXT_FIELDS)
            && ($node->slots === null || !$this->hasReportedField($node));
    }

    /**
     * Whether the write reports a field of a node in the extension: one that `FieldLossScan` finds, or a reference whose
     * `href` may differ from its definition.
     */
    private function hasReportedField(BlockExtension|InlineExtension $node): bool
    {
        foreach ((new NodeWalker($this->read->with($node, ['fallback' => []])))->all() as $at => $inner) {
            if (
                $at > 0 && (isset($inner->dir) || ($inner instanceof Link && $inner->key !== null)
                || $this->read->hasAny($inner, FieldLossScan::UNSPELLED_FIELDS[$inner->type()->value] ?? []))
            ) {
                return true;
            }
        }

        return false;
    }

    private function isNothing(Node $node): bool
    {
        if ($node instanceof InlineExtension || $node instanceof BlockExtension) {
            return $node->fallback === [] && $this->isWrittenAsFallback($node);
        }

        return $this->read->writesNothing($node) && !$this->read->hasAny($node, UnhostedFields::TEXT_FIELDS);
    }

    private function node(Node $node, string $path): void
    {
        // Its source record is the whole spelling.
        if (($node instanceof InlineExtension || $node instanceof BlockExtension) && $node->source !== null) {
            return;
        }
        $fields = $this->read->fieldValues($node);
        unset($fields['extensions']);
        // An extension without a source is written as its fallback.
        if ($node instanceof IncludeNode || isset($fields['fallback'])) {
            unset($fields['children']);
        }
        foreach ($fields as $field => $value) {
            $below = $path . '/' . $field;
            if ($value instanceof Node) {
                $this->node($value, $below);
            } else {
                $this->nodes($value, $below, $field === 'children' && $this->keepsContent($value));
            }
        }
    }

    /**
     * @param array<DecodedValue> $nodes
     * @param string $path
     * @param bool $canOmit Whether the list may lose a node that is written as nothing.
     */
    private function nodes(array $nodes, string $path, bool $canOmit): void
    {
        $joined = $canOmit ? $this->joinedTexts($nodes) : [];
        foreach ($nodes as $at => $node) {
            $below = $path . '/' . $at;
            if (is_array($node)) {
                $this->nodes($node, $below, false);
            } elseif ($node instanceof Node) {
                $omits = $this->isNothing($node) ? $canOmit && (!$node instanceof Text || isset($joined[$at]))
                    : $this->isWrittenAsFallback($node);
                if ($omits) {
                    $this->found[$below] = $node instanceof Text ? null : $this->loss($node, $below);
                } else {
                    $this->node($node, $below);
                }
            }
        }
    }

    /**
     * C2-A-040: the empty texts of a run that holds other text, which are no loss, since they are read back as part of it.
     * One that stands alone is a loss, which the write reports, as it does for one with `metadata`.
     *
     * @param array<DecodedValue> $nodes
     *
     * @return array<int|string, true>
     */
    private function joinedTexts(array $nodes): array
    {
        $joined = [];
        $run = [];
        $holdsText = false;
        foreach ([...$nodes, null] as $at => $node) {
            if (!$node instanceof Text) {
                $joined += $holdsText ? $run : [];
                $run = [];
                $holdsText = false;
            } elseif ($node->value !== '') {
                $holdsText = true;
            } elseif ($node->metadata === null) {
                $run[$at] = true;
            }
        }

        return $joined;
    }

    /**
     * Whether the list holds a node that is written as something, blanks aside. An emptied parent would be another loss.
     *
     * @param array<DecodedValue> $nodes
     */
    private function keepsContent(array $nodes): bool
    {
        foreach ($nodes as $node) {
            $blank = $node instanceof Text && trim($node->value) === '';
            if ($node instanceof Node && !$blank && !$this->isNothing($node)) {
                return true;
            }
        }

        return false;
    }

    private function loss(Node $node, string $path): Diagnostic
    {
        $type = $node->type()->value;

        return new Diagnostic(
            new RecordCode('structure-unspellable'),
            Severity::Warning,
            Channel::RenderLoss,
            "Carve source cannot spell a $type node here",
            $path,
        );
    }
}
