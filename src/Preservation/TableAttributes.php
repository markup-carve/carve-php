<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Enum\Dir;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Html\AttrValuePolicy;

/**
 * The `attributes` field of the matrix: which authored attributes, `lang` and `dir` of a table node a target loses. For
 * HTML the checks are the writer's own filters.
 *
 * @internal
 */
final class TableAttributes
{
    /**
     * The table keys the HTML writer reads as structure, not as attributes.
     *
     * @var array<string, true>
     */
    private const TABLE_KEYS = [
        'aligns' => true,
        'valigns' => true,
        'widths' => true,
        'header-rows' => true,
        'footer-rows' => true,
        'body-rows' => true,
        'body-header-rows' => true,
        'body-header-cols' => true,
    ];

    private readonly TableReason $reason;

    private readonly AttrValuePolicy $policy;

    public function __construct(
        private readonly TableFindings $findings,
        private readonly TableTarget $target,
        private readonly bool $tableDropped,
        private readonly bool $sourceLines,
        private readonly Options $settings,
    ) {
        $this->reason = $target === TableTarget::Markdown ? TableReason::Conditional : TableReason::Omitted;
        $this->policy = new AttrValuePolicy();
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param bool $rowHead The cell is in a row-header column of its body.
     * @param bool $omitted The target writes none of the node's attributes.
     * @param bool $inHead The cell is in the head group.
     */
    public function check(Node $node, string $path, bool $rowHead = false, bool $omitted = false, bool $inHead = false): void
    {
        $all = $this->target !== TableTarget::Html || $this->tableDropped || $node instanceof TableColumn || $omitted;
        $lang = property_exists($node, 'lang') && is_string($node->lang) ? $node->lang : null;
        $dir = property_exists($node, 'dir') && $node->dir instanceof Dir ? $node->dir : null;
        $this->language($lang, $dir, $path, $all);
        $attrs = $node instanceof Attributed ? $node->attributes() : null;
        if ($attrs === null) {
            return;
        }
        if ($all && $attrs->id !== null) {
            $this->findings->add($path . '/attrs/id', TableField::Attributes, $this->reason);
        }
        foreach ($attrs->classes ?? [] as $at => $value) {
            if ($all || $value === '' || $this->policy->blanksValue('class', $value)) {
                $this->findings->add($path . '/attrs/classes/' . $at, TableField::Attributes, $this->reason);
            }
        }
        foreach ($attrs->keyValues ?? [] as $at => [$name, $value]) {
            if (
                $all || $this->htmlOmits($node, $lang, $dir, $name, $value, $rowHead, $inHead)
                || $this->policy->blanksValue(strtolower($name), $value, $this->settings)
            ) {
                $this->findings->add($path . '/attrs/keyValues/' . $at, TableField::Attributes, $this->reason);
            }
        }
    }

    private function language(?string $lang, ?Dir $dir, string $path, bool $omitted): void
    {
        if ($lang !== null && ($omitted || $this->written('lang', $lang) !== $lang)) {
            $this->findings->add($path . '/lang', TableField::Attributes, $this->reason);
        }
        if ($omitted && $dir !== null) {
            $this->findings->add($path . '/dir', TableField::Attributes, $this->reason);
        }
    }

    private function htmlOmits(Node $node, ?string $lang, ?Dir $dir, string $name, string $value, bool $rowHead, bool $inHead): bool
    {
        $key = strtolower($name);
        if ($key === 'lang' && $lang !== null) {
            return $this->written('lang', $value) !== $this->written('lang', $lang);
        }
        if ($key === 'dir' && $dir !== null) {
            return $value !== $dir->value;
        }

        return $node instanceof TableColumn
            || ($node instanceof Table && isset(self::TABLE_KEYS[$key]))
            || ($node instanceof TableCell && $this->cellStructural($node, $key, $value, $rowHead, $inHead))
            || ($key === 'data-source-line' && $this->sourceLines && $this->positioned($node) && !$node instanceof TableCell)
            || ($key === 'style' && $this->settings->stripAuthoredStyle)
            || $this->policy->omitsName($key);
    }

    /**
     * A cell key the writer replaces by the structure it writes.
     */
    private function cellStructural(TableCell $cell, string $key, string $value, bool $rowHead, bool $inHead): bool
    {
        if ($key === 'colspan' || $key === 'rowspan') {
            $count = $key === 'colspan' ? $cell->colspan : $cell->rowspan;

            return $count === null || $count <= 1 || $value !== (string)$count;
        }
        if ($key === 'scope') {
            $scope = $cell->scope?->value;
            $written = $cell->header || $rowHead ? ($scope ?? ($inHead ? 'col' : 'row')) : $scope;

            return $written !== null && $value !== $written;
        }
        $ids = $cell->headerIds;

        return $key === 'headers' && $ids !== null && $value !== implode(' ', $ids);
    }

    private function positioned(Node $node): bool
    {
        return property_exists($node, 'pos') && $node->pos !== null;
    }

    /**
     * The value the writer keeps for an authored key under the default tests.
     */
    private function written(string $key, string $value): string
    {
        return $this->policy->blanksValue($key, $value) ? '' : $value;
    }
}
