<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownCopy;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownCopyRefs;
use MarkupCarve\Carve\Export\Typed\TypedStandIns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-094: a readonly copy charges the node count and the string bytes the engine's expansion pass charges.
 */
final class TypedMarkdownCopyTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: int, 2: int}>
     */
    public static function definitions(): array
    {
        return [
            // An enum field counts as the string the engine stores: `inline` for the mode of a use.
            'a nested use' => ['x {{ $t }}', 2, 24],
            'smart punctuation' => ['it\'s', 3, 42],
            'a note mark' => ['x[^n]', 2, 26],
        ];
    }

    #[DataProvider('definitions')]
    public function testACopyChargesWhatTheEngineCharges(string $body, int $count, int $bytes): void
    {
        $tree = Carve::parse('{$s}: ' . $body . "\n\n{{ \$s }}\n\n[^n]: N\n\n" . '{$t}: y' . "\n");
        $definition = $tree->children[0];
        self::assertInstanceOf(SnippetDefinition::class, $definition);
        $copier = new TypedMarkdownCopy(new TypedMarkdownCopyRefs($tree, Options::from([])), new TypedStandIns());
        $copier->reset();
        foreach ($definition->children as $child) {
            $copier->inline($child);
        }

        self::assertSame([$count, $bytes], [$copier->count, $copier->bytes]);
    }
}
