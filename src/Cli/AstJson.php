<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeNumbers;
use function is_array;

/**
 * The JSON the `ast` command writes where its flags change the tree.
 *
 * @internal
 */
final class AstJson
{
    /**
     * The tree without its positions or in an envelope, as the flags ask.
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    public function edited(string $encoded, bool $positions, bool $envelope): string
    {
        $tree = DeepJson::decode($encoded, true);
        if (!is_array($tree)) {
            throw new InputError('the AST is not a document', 'ast-json-invalid');
        }
        if (!$positions) {
            $this->removePositions($tree);
        }
        if ($envelope) {
            $wrapped = ['astVersion' => $tree['astVersion'] ?? AstVersion::CURRENT, 'document' => $tree];
            if (isset($tree['extensions'])) {
                $wrapped['extensions'] = $tree['extensions'];
            }
            $tree = $wrapped;
        }

        return (new TreeNumbers())->shortest(json_encode(
            $tree,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            DeepJson::DEPTH,
        ));
    }

    /**
     * @param array<string|int, mixed> $node
     */
    private function removePositions(array &$node): void
    {
        unset($node['pos']);
        foreach ($node as &$value) {
            if (is_array($value)) {
                $this->removePositions($value);
            }
        }
    }
}
