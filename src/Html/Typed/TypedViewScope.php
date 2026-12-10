<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;

/**
 * C2-N-053 to C2-N-055: the definitions of one file of a view, the first of each key (C2-B-085, C2-N-060). A key the
 * file does not define is looked up in the file that includes it, out to the top-level document.
 *
 * @internal
 */
final class TypedViewScope
{
    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition>
     */
    private array $links = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\Footnote>
     */
    private array $footnotes = [];

    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Generated\AbbreviationDef>
     */
    private array $abbreviations = [];

    /**
     * @param array<object> $blocks The blocks of the file, among which its definitions stand.
     * @param self|null $parent The scope of the file that includes this one.
     */
    public function __construct(array $blocks, public readonly ?self $parent = null)
    {
        foreach ($blocks as $block) {
            if ($block instanceof LinkReferenceDefinition) {
                $this->links[$block->key] ??= $block;
            } elseif ($block instanceof Footnote) {
                $this->footnotes[$block->key] ??= $block;
            } elseif ($block instanceof AbbreviationDef) {
                $this->abbreviations[$block->key] ??= $block;
            }
        }
    }

    public function link(string $key): ?LinkReferenceDefinition
    {
        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            if (isset($scope->links[$key])) {
                return $scope->links[$key];
            }
        }

        return null;
    }

    public function footnote(string $key): ?Footnote
    {
        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            if (isset($scope->footnotes[$key])) {
                return $scope->footnotes[$key];
            }
        }

        return null;
    }

    public function abbreviation(string $key): ?AbbreviationDef
    {
        for ($scope = $this; $scope !== null; $scope = $scope->parent) {
            if (isset($scope->abbreviations[$key])) {
                return $scope->abbreviations[$key];
            }
        }

        return null;
    }
}
