<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Diagnostics;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Diagnostics\ParseMessages;
use MarkupCarve\Carve\Node;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TypedParseMessagesTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: \MarkupCarve\Carve\Ast\NodeType, 3: int}>
     */
    public static function findings(): array
    {
        return [
            'unclosed code' => ['unclosed-code-fence', "```js\nx", NodeType::CodeBlock, -1],
            'unclosed div' => ['unclosed-container-fence', "::: note\nx", NodeType::Div, -1],
            'title syntax' => ['fence-title-syntax', "```js T\nx\n```", NodeType::CodeBlock, 6],
            'fence fallback' => ['fence-opener-fallback', "```js{.x}\nx\n```", NodeType::CodeBlock, 5],
            'malformed table' => ['delimited-table-malformed', "{table}\n```csv\na,\"b\n```", NodeType::Table, 17],
        ];
    }

    #[DataProvider('findings')]
    public function testFrameAndLegacyNodeWordTheSameFinding(
        string $code,
        string $source,
        NodeType $kind,
        int $from,
    ): void {
        $frame = new Frame(Frame::CODE, 0);
        $frame->node = $kind->value;
        $frame->end = strlen($source);
        $node = Node::at($kind->value, 0, strlen($source));

        self::assertSame(
            ParseMessages::of($code, $source, $node, $from),
            ParseMessages::ofFrame($code, $source, $frame, $kind, $from),
        );
    }
}
