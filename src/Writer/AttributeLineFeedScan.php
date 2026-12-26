<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\SnippetDefinitionAttrs;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-W-050, C2-W-011: one walk of a tree for attributes that no attribute block holds, nodes with a `fallback` and decorative
 * images. Paths are kept as a step stack and spelled only for a finding.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
final class AttributeLineFeedScan
{
    /**
     * The fields the scan does not walk into.
     *
     * @var array<string, true>
     */
    private const UNSCANNED_FIELDS = ['attrs' => true, 'metadata' => true, 'data' => true, 'pos' => true, 'segments' => true];

    /**
     * @var array<int, string> The path steps of the node being read.
     */
    private array $steps = [];

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $losses = [];

    /**
     * @var array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private array $classLosses = [];

    /**
     * @var array<string, true>
     */
    private array $fallbackNodes = [];

    /**
     * @var array<string, bool>
     */
    private array $sourceNodes = [];

    private bool $decorative = false;

    public function __construct(private readonly NodeRead $read, private readonly AttributeSpelling $spelling)
    {
    }

    public function scan(Node $tree): AttributeValueFindings
    {
        foreach ($this->read->childList($tree) as $at => $child) {
            $this->steps = ['children', (string)$at];
            $this->node($child);
        }

        return new AttributeValueFindings($this->losses, $this->classLosses, $this->fallbackNodes, $this->sourceNodes, $this->decorative);
    }

    private function node(Node $node): void
    {
        // A text leaf without attributes has no nested node or other field this scan can report.
        if ($node instanceof Text && $node->attrs === null) {
            return;
        }
        $fallback = $node->fallback ?? null;
        if (is_array($fallback) && ($fallback === [] || array_is_list($fallback))) {
            $this->fallbackNodes[$this->path()] = true;
        }
        if ($this->isSourceOnly($node)) {
            $this->sourceNodes[$this->path()] = $node instanceof BlockExtension && $this->isCaptioned($node);
        }
        if (($node->decorative ?? null) === true) {
            $this->decorative = true;
        }
        $attrs = $node->attrs ?? null;
        if ($attrs !== null || isset($node->lang)) {
            $this->fields($node);
        }
        if ($attrs instanceof Attributes || $attrs instanceof SnippetDefinitionAttrs) {
            $this->keyValues($attrs);
        }
        $include = $node instanceof IncludeNode;
        $depth = count($this->steps);
        foreach ($this->read->walkedFields($node) as $name => $value) {
            if (isset(self::UNSCANNED_FIELDS[$name]) || ($include && $name === 'children')) {
                continue;
            }
            $this->steps[$depth] = $name;
            if ($value instanceof Node) {
                $this->node($value);
            } else {
                $this->list($value);
            }
        }
        unset($this->steps[$depth]);
    }

    /**
     * @param array<DecodedValue> $value A list or map of nodes.
     */
    private function list(array $value): void
    {
        $depth = count($this->steps);
        foreach ($value as $at => $part) {
            if ($part instanceof Node) {
                if ($part instanceof Text && $part->attrs === null) {
                    continue;
                }
                $this->steps[$depth] = (string)$at;
                $this->node($part);
            } elseif (is_array($part)) {
                $this->steps[$depth] = (string)$at;
                $this->list($part);
            }
        }
        unset($this->steps[$depth]);
    }

    /**
     * C2-X-023: whether `$node` may be written as its source alone. The children of an unqualified extension are its content.
     */
    private function isSourceOnly(Node $node): bool
    {
        return ($node instanceof BlockExtension
            || ($node instanceof InlineExtension && str_contains($node->name, Position::QUALIFIED_NAME_SEPARATOR)))
            && $node->source !== null;
    }

    /**
     * C2-X-026: whether the caption of the code block that a fence falls back to is written below the source.
     */
    private function isCaptioned(BlockExtension $node): bool
    {
        return $node->source?->form === BlockExtensionForm::Fence && count($node->fallback) === 1
            && $node->fallback[0] instanceof CodeBlock;
    }

    private function fields(Node $node): void
    {
        $changed = $this->spelling->changedFields($node);
        foreach ($changed as $field) {
            $this->losses[] = $this->loss($node, $field);
        }
        if (($changed[0] ?? '') !== 'attrs' && $this->spelling->splitsClass($node)) {
            $this->classLosses[] = $this->loss($node, 'attrs');
        }
    }

    private function loss(Node $node, string $field): Diagnostic
    {
        return new Diagnostic(
            new RecordCode('field-unspellable'),
            Severity::Warning,
            Channel::RenderLoss,
            "Carve source cannot spell the $field field of a {$node->type()->value} node here",
            $this->path() . '/' . $field,
        );
    }

    private function keyValues(Attributes|SnippetDefinitionAttrs $attrs): void
    {
        foreach ($attrs->keyValues ?? [] as $at => [$key, $value]) {
            if (BraceBlock::isKey($key) && str_contains($value, "\n")) {
                $this->losses[] = new Diagnostic(
                    new RecordCode(
                        'field-unspellable',
                    ),
                    Severity::Warning,
                    Channel::RenderLoss,
                    'Carve source cannot spell an attribute value with a line feed',
                    $this->path() . '/attrs/keyValues/' . $at . '/1',
                );
            }
        }
    }

    private function path(): string
    {
        $path = '';
        foreach ($this->steps as $step) {
            $path .= '/' . (strpbrk($step, '~/') === false ? $step : str_replace(['~', '/'], ['~0', '~1'], $step));
        }

        return $path;
    }
}
