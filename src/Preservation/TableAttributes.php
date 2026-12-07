<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Html\AttrValuePolicy;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Options;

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

    public function __construct(
        private readonly TableFindings $findings,
        private readonly TableTarget $target,
        private readonly bool $tableDropped,
        private readonly bool $sourceLines,
        private readonly Options $settings,
    ) {
        $this->reason = $target === TableTarget::Markdown ? TableReason::Conditional : TableReason::Omitted;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param string $path
     * @param bool $rowHead The cell is in a row-header column of its body.
     * @param bool $omitted The target writes none of the node's attributes.
     * @param bool $inHead The cell is in the head group.
     */
    public function check(Node $node, string $path, bool $rowHead = false, bool $omitted = false, bool $inHead = false): void
    {
        $all = $this->target !== TableTarget::Html || $this->tableDropped || $node->type === 'table_column' || $omitted;
        $this->language($node, $path, $all);
        $attrs = $node->f['attrs'] ?? null;
        if (!$attrs instanceof Attrs) {
            return;
        }
        if ($all && $attrs->id !== null) {
            $this->findings->add($path . '/attrs/id', TableField::Attributes, $this->reason);
        }
        foreach ($attrs->classes as $at => $value) {
            if ($all || $value === '' || (new AttrValuePolicy())->blanksValue('class', $value)) {
                $this->findings->add($path . '/attrs/classes/' . $at, TableField::Attributes, $this->reason);
            }
        }
        foreach ($attrs->pairs as $at => [$name, $value]) {
            if (
                $all || $this->htmlOmits($node, $name, $value, $rowHead, $inHead)
                || (new AttrValuePolicy())->blanksValue(strtolower($name), $value, $this->settings)
            ) {
                $this->findings->add($path . '/attrs/keyValues/' . $at, TableField::Attributes, $this->reason);
            }
        }
    }

    private function language(Node $node, string $path, bool $omitted): void
    {
        $lang = $node->f['lang'] ?? null;
        if (is_string($lang) && ($omitted || $this->written('lang', $lang) !== $lang)) {
            $this->findings->add($path . '/lang', TableField::Attributes, $this->reason);
        }
        if ($omitted && is_string($node->f['dir'] ?? null)) {
            $this->findings->add($path . '/dir', TableField::Attributes, $this->reason);
        }
    }

    private function htmlOmits(Node $node, string $name, string $value, bool $rowHead, bool $inHead): bool
    {
        $key = strtolower($name);
        $lang = $node->f['lang'] ?? null;
        if ($key === 'lang' && is_string($lang)) {
            return $this->written('lang', $value) !== $this->written('lang', $lang);
        }
        $dir = $node->f['dir'] ?? null;
        if ($key === 'dir' && is_string($dir)) {
            return $value !== $dir;
        }

        return $node->type === 'table_column'
            || ($node->type === 'table' && isset(self::TABLE_KEYS[$key]))
            || $this->cellStructural($node, $key, $value, $rowHead, $inHead)
            || ($key === 'data-source-line' && $this->sourceLines && $this->positioned($node) && $node->type !== 'table_cell')
            || ($key === 'style' && $this->settings->stripAuthoredStyle)
            || (new AttrValuePolicy())->omitsName($key);
    }

    /**
     * A cell key the writer replaces by the structure it writes.
     */
    private function cellStructural(Node $node, string $key, string $value, bool $rowHead, bool $inHead): bool
    {
        if ($node->type !== 'table_cell') {
            return false;
        }
        if ($key === 'colspan' || $key === 'rowspan') {
            $count = $node->f[$key] ?? null;

            return !is_int($count) || $count <= 1 || $value !== (string)$count;
        }
        if ($key === 'scope') {
            $scope = $node->f['scope'] ?? null;
            $written = ($node->f['header'] ?? false) === true || $rowHead ? ($scope ?? ($inHead ? 'col' : 'row')) : $scope;

            return is_string($written) && $value !== $written;
        }
        $ids = $node->f['headerIds'] ?? null;

        return $key === 'headers' && is_array($ids) && $value !== implode(' ', array_filter($ids, 'is_string'));
    }

    private function positioned(Node $node): bool
    {
        return $node->start >= 0 || $node->treePos !== '';
    }

    /**
     * The value the writer keeps for an authored key under the default tests.
     */
    private function written(string $key, string $value): string
    {
        return (new AttrValuePolicy())->blanksValue($key, $value) ? '' : $value;
    }
}
