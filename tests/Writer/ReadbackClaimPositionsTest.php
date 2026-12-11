<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use MarkupCarve\Carve\Writer\ReadbackParse;
use PHPUnit\Framework\TestCase;

/**
 * A writer read-back without positions hands a claim transform the positioned node the engine parse hands it.
 */
final class ReadbackClaimPositionsTest extends TestCase
{
    /**
     * @var list<list<string>>
     */
    private array $seen = [];

    public function testAnUnpositionedReadBackKeepsTheClaimPositions(): void
    {
        $source = "Intro.\n\n::: item\nx *y*\n:::\n\n> ::: item\n> z\n> :::\n";
        $extensions = [$this->definition()];

        $engineSeen = EngineOracleFixture::load('ReadbackClaimPositionsTest/seen')[$source];
        (new ReadbackParse($extensions))->tree($source);

        self::assertSame($engineSeen, $this->taken());
        self::assertNotSame([], $engineSeen);
        self::assertStringNotContainsString(':-', implode(' ', array_merge(...$engineSeen)));
    }

    private function definition(): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'm.item',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'item'),
            transform: function (Claim $claim): BlockExtension {
                $positions = [];
                foreach ((new NodeWalker($claim->typedNode()))->walk() as $node) {
                    $pos = $node->pos ?? null;
                    $positions[] = $node->type()->value . ($pos === null ? ':-' : ':' . $pos->startOffset . '-' . $pos->endOffset);
                }
                $this->seen[] = $positions;

                return new BlockExtension(children: [new Paragraph([new Text('b')])], name: 'm.item', version: '1', fallback: []);
            },
        );
    }

    /**
     * @return list<list<string>>
     */
    private function taken(): array
    {
        $seen = $this->seen;
        $this->seen = [];

        return $seen;
    }
}
