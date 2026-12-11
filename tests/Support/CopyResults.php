<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Writer\FlatSlots;
use MarkupCarve\Carve\Writer\LineEndBlanks;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\ReadonlyInput;

/**
 * The results of the writer's tree copies, in array form, for `ReadonlyPathCopiesTest`.
 * `tests/fixtures/writer/tree-copies.json` holds their hashes for the writer's former array form of each tree (#6658).
 */
final class CopyResults
{
    /**
     * The fields that hold value objects on a readonly node.
     *
     * @var array<string>
     */
    public const VALUE_FIELDS = ['attrs', 'metadata', 'data', 'pos', 'segments'];

    /**
     * The flattened slots and their losses, null where no slot changes.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $tree
     *
     * @return array<mixed>|null
     */
    public static function flatSlots(Node|array $tree): ?array
    {
        $flat = FlatSlots::of(new NodeRead(), $tree);
        if ($flat === null) {
            return null;
        }
        $lost = [new Diagnostic(new RecordCode('write-loss'), Severity::Warning, Channel::RenderLoss, 'lost', '/children/0/children/0')];

        return [self::array($flat->children), self::losses($flat->losses([])), self::losses($flat->losses($lost))];
    }

    /**
     * The tree without its line-end blanks and the texts that went.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $tree
     *
     * @return array<mixed>
     */
    public static function lineEnds(Node|array $tree): array
    {
        $removed = [];
        $trimmed = LineEndBlanks::trimmed($tree, [], $removed);

        return [self::array($trimmed), $removed];
    }

    /**
     * The tree with `!` behind every text value and every attribute value, null where nothing changes.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $tree
     *
     * @return array<mixed>|null
     */
    public static function eachNode(Node|array $tree): ?array
    {
        $read = new NodeRead();
        $edit = static function (Node|array $node) use ($read, &$edit): Node|array|null {
            $node = $read->is($node, NodeType::Text) ? $read->withValue($node, $read->value($node) . '!') : $node;
            $pairs = $read->keyValues($node);
            if ($pairs !== []) {
                $node = $read->withKeyValues($node, array_map(static fn (array $pair): array => [$pair[0], $pair[1] . '!'], $pairs));
            }

            return $read->withEachNode($node, $edit, self::VALUE_FIELDS) ?? $node;
        };
        $edited = $read->withEachNode($tree, $edit, self::VALUE_FIELDS);

        return $edited === null ? null : self::array($edited);
    }

    public static function hash(mixed $value): string
    {
        return md5((string)json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $losses
     *
     * @return list<array{string, string|null, string}>
     */
    private static function losses(array $losses): array
    {
        return array_map(static fn (Diagnostic $loss): array => [$loss->code->value, $loss->path, $loss->message], $losses);
    }

    /**
     * The array form of `$node`, the readonly nodes inside an array tree included.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     *
     * @return array<mixed>
     */
    private static function array(Node|array $node): array
    {
        if ($node instanceof Node) {
            return (new ReadonlyInput(kinds: true))->subtree($node);
        }

        return array_map(
            static fn (mixed $value): mixed => $value instanceof Node || is_array($value) ? self::array($value) : $value,
            $node,
        );
    }
}
