<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\AstVersion;
use function is_array;

/**
 * The JSON the `ast` command writes where its flags change the tree.
 *
 * @internal
 */
final class AstJson
{
    /**
     * Snippet copies nest deeper than any source may, past the 512 levels PHP reads and writes by default.
     *
     * @var int
     */
    private const DEPTH = 100000;

    /**
     * The tree without its positions or in an envelope, as the flags ask.
     *
     * @throws \MarkupCarve\Carve\Cli\InputError
     */
    public function edited(string $encoded, bool $positions, bool $envelope): string
    {
        $tree = json_decode($encoded, true, self::DEPTH, JSON_THROW_ON_ERROR);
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

        return json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR, self::DEPTH);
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
